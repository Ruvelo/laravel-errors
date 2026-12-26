<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Ruvelo\Errors\Events\MonitorFailed;
use Ruvelo\Errors\Events\MonitorMissed;
use Ruvelo\Errors\Events\MonitorRecovered;
use Ruvelo\Errors\Events\MonitorStuck;
use Ruvelo\Errors\Models\Monitor;
use Ruvelo\Errors\Notifications\MonitorNotification;
use Ruvelo\Errors\Tests\TestCase;

final class CronsTest extends TestCase
{
    private bool $fail = false;

    private int $ran = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // As php artisan does it: Laravel leaves this out under tests.
        $kernel = $this->app->make(Kernel::class);
        $this->assertInstanceOf(ConsoleKernel::class, $kernel);
        $kernel->rerouteSymfonyCommandEvents();

        Carbon::setTestNow('2026-12-25 10:00:30');
        config(['errors.crons.enabled' => true, 'errors.notifications.mail' => ['ops@shop.test']]);
        Notification::fake();
        Gate::define('viewErrors', fn ($user = null): bool => true);

        $this->app->make(Schedule::class)->call(function (): void {
            $this->ran++;

            if ($this->fail) {
                throw new RuntimeException('Stock feed is down');
            }
        })->everyMinute()->name('sync-stock');
    }

    private function sync(): ?Monitor
    {
        return Monitor::query()->where('name', 'sync-stock')->first();
    }

    public function test_off_by_default_nothing_is_written(): void
    {
        config(['errors.crons.enabled' => false]);

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame(1, $this->ran);
        $this->assertSame(0, Monitor::query()->count());
    }

    public function test_each_run_is_kept_with_how_long_it_took_and_when_it_is_due_next(): void
    {
        $this->artisan('schedule:run')->assertSuccessful();

        $monitor = $this->sync();
        $this->assertNotNull($monitor);
        $this->assertSame('ok', $monitor->status);
        $this->assertSame('* * * * *', $monitor->expression);
        $this->assertNotNull($monitor->last_duration_ms);
        $this->assertSame('2026-12-25 10:01:00', $monitor->next_due_at?->toDateTimeString());
        $this->assertCount(1, $monitor->runs ?? []);
        $this->assertSame('ok', ($monitor->runs ?? [])[0]['status']);

        $scheduler = Monitor::query()->where('key', Monitor::keyFor(Monitor::SCHEDULER))->first();
        $this->assertSame('2026-12-25 10:00:30', $scheduler?->last_started_at?->toDateTimeString());
    }

    public function test_it_alerts_after_two_failures_in_a_row_once_then_when_it_is_fine_again(): void
    {
        Event::fake([MonitorFailed::class, MonitorRecovered::class]);
        $this->fail = true;

        $this->artisan('schedule:run');
        $this->assertSame('failed', $this->sync()?->status);
        Notification::assertSentOnDemandTimes(MonitorNotification::class, 0);

        Carbon::setTestNow('2026-12-25 10:01:30');
        $this->artisan('schedule:run');
        Carbon::setTestNow('2026-12-25 10:02:30');
        $this->artisan('schedule:run');

        $this->assertSame(3, $this->sync()?->failures);
        Notification::assertSentOnDemand(MonitorNotification::class, fn (MonitorNotification $n): bool => $n->kind === 'failed' && $n->what === 'failed 2 times in a row');
        Notification::assertSentOnDemandTimes(MonitorNotification::class, 1);
        Event::assertDispatchedTimes(MonitorFailed::class, 1);
        Event::assertDispatched(MonitorFailed::class, fn (MonitorFailed $e): bool => $e->failures === 2 && $e->monitor->name === 'sync-stock');

        // A new process, as each schedule:run is: Laravel 12 keeps a callback's last exception.
        $this->fail = false;
        $this->app->forgetInstance(Schedule::class);
        $this->app->make(Schedule::class)->call(fn () => null)->everyMinute()->name('sync-stock');
        Carbon::setTestNow('2026-12-25 10:03:30');
        $this->artisan('schedule:run');

        $this->assertSame('ok', $this->sync()?->status);
        $this->assertSame(0, $this->sync()?->failures);
        Notification::assertSentOnDemand(MonitorNotification::class, fn (MonitorNotification $n): bool => $n->kind === 'recovered');
        Event::assertDispatchedTimes(MonitorRecovered::class, 1);
        $this->assertSame(['failed', 'failed', 'failed', 'ok'], array_column($this->sync()->runs ?? [], 'status'));
    }

    public function test_a_task_that_should_have_started_and_did_not_is_missed_once(): void
    {
        Event::fake([MonitorMissed::class]);
        $this->artisan('schedule:run');
        Monitor::query()->where('name', 'sync-stock')->update(['next_due_at' => '2026-12-25 09:50:00', 'last_started_at' => '2026-12-25 09:40:00']);

        // A schedule that no longer runs the task: nothing starts it.
        $this->app->forgetInstance(Schedule::class);
        $schedule = $this->app->make(Schedule::class);
        $schedule->call(fn () => null)->dailyAt('03:00')->name('sync-stock');
        $this->artisan('schedule:run');
        $this->artisan('schedule:run');

        $monitor = $this->sync();
        $this->assertSame('missed', $monitor?->status);
        $this->assertSame('2026-12-26 03:00:00', $monitor?->next_due_at?->toDateTimeString());
        $this->assertSame('missed', ($monitor?->runs ?? [])[1]['status'] ?? null);
        Notification::assertSentOnDemandTimes(MonitorNotification::class, 1);
        Notification::assertSentOnDemand(MonitorNotification::class, fn (MonitorNotification $n): bool => $n->kind === 'missed'
            && str_contains($n->title(), 'Missed in Shop: sync-stock'));
        Event::assertDispatchedTimes(MonitorMissed::class, 1);
        Event::assertDispatched(MonitorMissed::class, fn (MonitorMissed $e): bool => $e->due->toDateTimeString() === '2026-12-25 09:50:00');
    }

    public function test_a_task_running_far_too_long_is_stuck_and_goes_to_the_hooks(): void
    {
        config(['errors.notifications.mail' => [], 'errors.notifications.webhook' => 'https://ops.shop.test/errors']);
        Http::fake(['*' => Http::response('ok')]);
        Event::fake([MonitorStuck::class]);

        Monitor::query()->create(['key' => Monitor::keyFor('sync-stock'), 'name' => 'sync-stock', 'status' => 'running', 'last_started_at' => '2026-12-25 08:30:00']);
        $this->app->forgetInstance(Schedule::class);
        $this->app->make(Schedule::class)->call(fn () => null)->dailyAt('03:00')->name('sync-stock');

        $this->artisan('schedule:run');
        $this->artisan('schedule:run');

        $this->assertSame('stuck', $this->sync()?->status);
        Http::assertSentCount(1);
        Event::assertDispatchedTimes(MonitorStuck::class, 1);
        Http::assertSent(fn (Request $r): bool => $r['kind'] === 'cron.stuck' && $r['monitor']['name'] === 'sync-stock');
    }

    public function test_the_crons_page_lists_the_tasks_and_the_scheduler(): void
    {
        $this->fail = true;
        $this->artisan('schedule:run');

        $this->get('/errors/crons')->assertOk()
            ->assertSee('sync-stock')
            ->assertSee('Failed')
            ->assertSee('The scheduler last ran');

        $this->get('/errors')->assertSee('Crons');
    }

    public function test_without_the_tables_the_schedule_still_runs(): void
    {
        Schema::drop('error_monitors');
        $this->schemaChanged();

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame(1, $this->ran);
        $this->get('/errors/crons')->assertOk()->assertSee('php artisan migrate');
    }

    public function test_doctor_says_when_the_scheduler_last_ran(): void
    {
        $this->artisan('errors:doctor')->expectsOutputToContain('the scheduler hasn’t run since');

        $this->artisan('schedule:run');

        $this->artisan('errors:doctor')->expectsOutputToContain('the scheduler last ran');
    }
}
