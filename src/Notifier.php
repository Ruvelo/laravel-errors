<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Closure;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Ruvelo\Errors\Alerts\Hooks;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\ErrorNotification;
use Ruvelo\Errors\Notifications\QueuedErrorNotification;

/**
 * Tells people about an error: a new one or one that came back (at most
 * once per error per cooldown), one that woke from its snooze, or one an
 * alert rule caught. By mail, to the app's users, and to Slack, Discord or
 * a webhook when set.
 *
 * @internal
 */
final class Notifier
{
    /** @var (Closure(Issue, string): iterable<object>)|null */
    private ?Closure $using = null;

    public function __construct(private readonly Hooks $hooks) {}

    /**
     * @param  Closure(Issue, string): iterable<object>  $callback  The app's users to tell, for an issue and 'new' or 'regression'
     */
    public function using(Closure $callback): void
    {
        $this->using = $callback;
    }

    /**
     * @param  'new'|'regression'|'woke'|'alert'  $kind
     * @param  string|null  $reason  For an alert: what it caught ("more than 100 times in an hour")
     */
    public function notify(Issue $issue, string $kind, ?string $reason = null): void
    {
        $mail = array_values(array_filter((array) config('errors.notifications.mail', []), fn ($address): bool => is_string($address) && $address !== ''));
        $users = $this->using === null ? [] : collect(($this->using)($issue, $kind))->filter(fn ($user): bool => is_object($user))->values()->all();

        $hooks = $this->hooks->any();

        if ($mail === [] && $users === [] && ! $hooks) {
            return;
        }

        // A woken error and an alert are news of their own; alerts are counted once by their rule.
        if (in_array($kind, ['new', 'regression'], true) && ! $this->claim($issue)) {
            return;
        }

        if ($kind === 'woke') {
            $this->claim($issue);
        }

        $notification = $this->notification($issue, $kind, $reason);

        if ($mail !== []) {
            $route = new AnonymousNotifiable;
            $route->route('mail', $mail);
            $route->notify($notification);
        }

        foreach ($users as $user) {
            Notification::send($user, $notification);
        }

        if ($hooks) {
            $this->hooks->send($notification->title(), $notification->summary(), Errors::url($issue), $notification->payload());
        }
    }

    /**
     * News that isn't one error's (a missed cron, the week's summary): to
     * the mail addresses and the webhooks.
     *
     * @param  array<string, mixed>  $payload  What a webhook receives
     * @return bool Whether there was anywhere to send it
     */
    public function broadcast(BaseNotification $notification, string $title, string $text, ?string $url, array $payload): bool
    {
        $mail = array_values(array_filter((array) config('errors.notifications.mail', []), fn ($address): bool => is_string($address) && $address !== ''));
        $hooks = $this->hooks->any();

        if ($mail !== []) {
            (new AnonymousNotifiable)->route('mail', $mail)->notify($notification);
        }

        if ($hooks) {
            $this->hooks->send($title, $text, $url, $payload);
        }

        return $mail !== [] || $hooks;
    }

    /**
     * Sent now, or by a queue worker with errors.notifications.queue: true
     * for the default queue, or a queue's name.
     *
     * @param  'new'|'regression'|'woke'|'alert'  $kind
     */
    private function notification(Issue $issue, string $kind, ?string $reason): ErrorNotification|QueuedErrorNotification
    {
        $queue = config('errors.notifications.queue');

        if ($queue === null || $queue === false || $queue === '') {
            return new ErrorNotification($issue, $kind, $reason);
        }

        $notification = new QueuedErrorNotification($issue, $kind, $reason);

        return is_string($queue) ? $notification->onQueue($queue) : $notification;
    }

    /** Marks the issue as notified, unless it was within the cooldown. */
    private function claim(Issue $issue): bool
    {
        $cooldown = max(0, (int) config('errors.notifications.cooldown_minutes', 60));
        $now = Carbon::now();

        $claimed = Issue::query()
            ->whereKey($issue->getKey())
            ->where(fn ($query) => $query->whereNull('notified_at')->orWhere('notified_at', '<=', $now->copy()->subMinutes($cooldown)))
            ->update(['notified_at' => $now]);

        if ($claimed > 0) {
            $issue->notified_at = $now;
        }

        return $claimed > 0;
    }
}
