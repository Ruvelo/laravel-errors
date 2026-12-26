<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Crons;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Ruvelo\Errors\Capture\Text;
use Ruvelo\Errors\Events\MonitorFailed;
use Ruvelo\Errors\Events\MonitorMissed;
use Ruvelo\Errors\Events\MonitorRecovered;
use Ruvelo\Errors\Events\MonitorStuck;
use Ruvelo\Errors\Models\Monitor;
use Ruvelo\Errors\Notifications\MonitorNotification;
use Ruvelo\Errors\Notifier;
use Ruvelo\Errors\Schema;
use Throwable;

/**
 * Watches the app's scheduled tasks (errors.crons): each run's start, end,
 * outcome and length, and when it's due next. Each time the scheduler
 * runs, a task that should have started and didn't is missed, and one
 * running far too long is stuck. Alerts go out when a task is missed,
 * fails twice in a row or gets stuck, and when it's fine again.
 *
 * @internal
 */
final class Monitors
{
    private const RUNS = 30;

    public function __construct(private readonly Notifier $notifier) {}

    public static function enabled(): bool
    {
        return (bool) config('errors.crons.enabled', false) && Schema::has('error_monitors');
    }

    public function starting(Event $task): void
    {
        $monitor = $this->monitor($task);
        $monitor->forceFill(['status' => 'running', 'last_started_at' => Carbon::now(), 'expression' => mb_substr($task->expression, 0, 64)])->save();
    }

    /** A run that ended: ok, or failed with a non-zero exit code. */
    public function finished(Event $task, float $seconds): void
    {
        $this->ended($task, $task->exitCode !== null && $task->exitCode !== 0 ? 'failed' : 'ok', (int) round($seconds * 1000));
    }

    /** An exception, or a non-zero exit Laravel already said finished. */
    public function failed(Event $task): void
    {
        $monitor = $this->monitor($task);

        if ($monitor->status === 'failed' && $monitor->last_finished_at !== null && $monitor->last_started_at !== null && $monitor->last_finished_at->gte($monitor->last_started_at)) {
            return;
        }

        $ms = $monitor->last_started_at === null ? null : (int) $monitor->last_started_at->diffInMilliseconds(Carbon::now());
        $this->ended($task, 'failed', $ms);
    }

    public function skipped(Event $task): void
    {
        $monitor = $this->monitor($task);
        $this->record($monitor, 'skipped', null);
        $monitor->forceFill(['status' => 'skipped', 'next_due_at' => $this->nextDue($task)])->save();
    }

    /**
     * As schedule:run starts: the scheduler's heartbeat, then each task of
     * the schedule that was due and didn't start, or is stuck.
     */
    public function check(Schedule $schedule): void
    {
        $now = Carbon::now();
        $heartbeat = Monitor::query()->firstOrNew(['key' => Monitor::keyFor(Monitor::SCHEDULER)], ['name' => Monitor::SCHEDULER]);
        $heartbeat->forceFill(['status' => 'ok', 'last_started_at' => $now, 'last_finished_at' => $now])->save();

        $tasks = [];

        foreach ($schedule->events() as $task) {
            $tasks[Monitor::keyFor($this->name($task))] = $task;
        }

        if ($tasks === []) {
            return;
        }

        $grace = max(1, (int) config('errors.crons.grace_minutes', 5));
        $stuckAfter = max(1, (int) config('errors.crons.stuck_minutes', 60));

        foreach (Monitor::query()->whereIn('key', array_keys($tasks))->get() as $monitor) {
            $task = $tasks[$monitor->key];

            $started = $monitor->last_started_at;

            if ($monitor->status === 'running' && $started !== null && $started->lt($now->copy()->subMinutes($stuckAfter))) {
                if ($monitor->alerted !== 'stuck') {
                    $monitor->forceFill(['status' => 'stuck', 'alerted' => 'stuck'])->save();
                    event(new MonitorStuck($monitor));
                    $this->alert($monitor, 'stuck', 'started '.$started->diffForHumans().' and hasn’t finished');
                }

                continue;
            }

            $due = $monitor->next_due_at;

            if ($due === null || $due->gte($now->copy()->subMinutes($grace)) || ($monitor->last_started_at !== null && $monitor->last_started_at->gte($due))) {
                continue;
            }

            // Only the first scheduler to see it says so.
            $claimed = Monitor::query()->whereKey($monitor->id)->where('next_due_at', $due)->update(['next_due_at' => $this->nextDue($task), 'status' => 'missed']) > 0;

            if ($claimed) {
                $monitor->refresh();
                $this->record($monitor, 'missed', null, $due);

                if ($monitor->alerted !== 'missed') {
                    $monitor->forceFill(['alerted' => 'missed'])->save();
                    event(new MonitorMissed($monitor, $due));
                    $this->alert($monitor, 'missed', 'was due '.$due->toDayDateTimeString().' and didn’t start');
                }
            }
        }
    }

    private function ended(Event $task, string $status, ?int $ms): void
    {
        $monitor = $this->monitor($task);
        $failures = $status === 'failed' ? $monitor->failures + 1 : 0;
        $alerted = $monitor->alerted;

        $monitor->forceFill([
            'status' => $status,
            'last_finished_at' => Carbon::now(),
            'last_duration_ms' => $ms,
            'failures' => $failures,
            'next_due_at' => $this->nextDue($task),
        ]);
        $this->record($monitor, $status, $ms);

        $after = max(1, (int) config('errors.crons.failures', 2));

        if ($status === 'failed' && $failures >= $after && $alerted !== 'failed') {
            $monitor->forceFill(['alerted' => 'failed'])->save();
            event(new MonitorFailed($monitor, $failures));
            $this->alert($monitor, 'failed', 'failed '.$failures.' times in a row');
        } elseif ($status === 'ok' && $alerted !== null) {
            $monitor->forceFill(['alerted' => null])->save();
            event(new MonitorRecovered($monitor));
            $this->alert($monitor, 'recovered', 'ran fine again'.($ms === null ? '' : ', in '.Monitor::duration($ms)));
        } else {
            $monitor->save();
        }
    }

    private function record(Monitor $monitor, string $status, ?int $ms, ?Carbon $at = null): void
    {
        $runs = $monitor->runs ?? [];
        $runs[] = array_filter(['at' => ($at ?? Carbon::now())->toIso8601String(), 'status' => $status, 'ms' => $ms], fn ($value): bool => $value !== null);
        $monitor->runs = array_slice($runs, -self::RUNS);
        $monitor->save();
    }

    private function monitor(Event $task): Monitor
    {
        $name = $this->name($task);

        return Monitor::query()->firstOrCreate(['key' => Monitor::keyFor($name)], ['name' => $name, 'expression' => mb_substr($task->expression, 0, 64)]);
    }

    /** The task's name: its description, or its command without the PHP binary. */
    private function name(Event $task): string
    {
        $name = (string) $task->getSummaryForDisplay();
        $name = (string) preg_replace("~^'?[^ ']*php[^ ']*'? '?artisan'? ~", '', $name);

        return Text::clean(str_replace("'", '', $name), 190);
    }

    private function nextDue(Event $task): ?Carbon
    {
        try {
            return Carbon::instance($task->nextRunDate(Carbon::now()))->setTimezone((string) config('app.timezone', 'UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  'missed'|'failed'|'stuck'|'recovered'  $kind */
    private function alert(Monitor $monitor, string $kind, string $what): void
    {
        $notification = new MonitorNotification($monitor, $kind, $what);
        $url = Route::has('errors.crons') ? route('errors.crons') : null;

        $this->notifier->broadcast($notification, $notification->title(), $monitor->name.' '.$what.'.', $url, [
            'kind' => 'cron.'.$kind,
            'app' => (string) config('app.name', 'Laravel'),
            'monitor' => ['name' => $monitor->name, 'expression' => $monitor->expression, 'status' => $monitor->status, 'failures' => $monitor->failures, 'what' => $what],
        ]);
    }
}
