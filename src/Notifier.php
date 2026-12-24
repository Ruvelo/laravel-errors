<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Closure;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\ErrorNotification;

/**
 * Tells people about a new error or one that came back, at most once per
 * error per cooldown.
 *
 * @internal
 */
final class Notifier
{
    /** @var (Closure(Issue, string): iterable<object>)|null */
    private ?Closure $using = null;

    /**
     * @param  Closure(Issue, string): iterable<object>  $callback  The app's users to tell, for an issue and 'new' or 'regression'
     */
    public function using(Closure $callback): void
    {
        $this->using = $callback;
    }

    /**
     * @param  'new'|'regression'  $kind
     */
    public function notify(Issue $issue, string $kind): void
    {
        $mail = array_values(array_filter((array) config('errors.notifications.mail', []), fn ($address): bool => is_string($address) && $address !== ''));
        $users = $this->using === null ? [] : collect(($this->using)($issue, $kind))->filter(fn ($user): bool => is_object($user))->values()->all();

        if ($mail === [] && $users === []) {
            return;
        }

        if (! $this->claim($issue)) {
            return;
        }

        $notification = new ErrorNotification($issue, $kind);

        if ($mail !== []) {
            $route = new AnonymousNotifiable;
            $route->route('mail', $mail);
            $route->notify($notification);
        }

        foreach ($users as $user) {
            Notification::send($user, $notification);
        }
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
