<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Assert as PHPUnit;
use Ruvelo\Errors\Capture\Breadcrumbs;
use Ruvelo\Errors\Capture\Fingerprint;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Models\Activity;
use Ruvelo\Errors\Models\Issue;
use Throwable;

/**
 * The package's API, also as the Errors facade.
 */
class Errors
{
    public function __construct(
        private readonly Recorder $recorder,
        private readonly Notifier $notifier,
        private readonly Writer $writer,
        private readonly Workflow $workflow,
    ) {}

    /**
     * Adds a breadcrumb: something that happened, kept with the next error
     * of this request, job or command.
     *
     * @param  array<string, mixed>  $data  Scalars only are kept
     */
    public function breadcrumb(string $category, string $message, array $data = [], string $level = 'info'): void
    {
        app(Breadcrumbs::class)->add($category, $message, $data, $level);
    }

    /**
     * Records an exception you caught, as report() would. Laravel's report()
     * already records it; this skips the rest of Laravel's reporting.
     */
    public function record(Throwable $e): void
    {
        $this->recorder->capture($e);
    }

    /**
     * For your own error page's feedback form (errors.feedback): the error
     * this request just reported, sealed. Null when feedback is off or
     * nothing was reported. @errorsFeedback writes the whole form.
     */
    public function lastEventToken(): ?string
    {
        return $this->recorder->lastEventToken();
    }

    /** Writes errors waiting for the end of the request now. */
    public function flush(): void
    {
        $this->recorder->flush();
    }

    /**
     * Who in the app to tell about a new error or one that came back, as
     * well as the addresses in errors.notifications.mail.
     *
     * @param  Closure(Issue, string): iterable<object>  $callback  Gets the issue and 'new' or 'regression'
     */
    public function notifyUsing(Closure $callback): void
    {
        $this->notifier->using($callback);
    }

    /**
     * Decide which errors are the same: return a string to group an
     * exception under, or null for the default grouping.
     *
     * @param  (Closure(Throwable): ?string)|null  $callback
     */
    public function fingerprintUsing(?Closure $callback): void
    {
        Fingerprint::using($callback);
    }

    /** By id or fingerprint. */
    public function find(int|string $issue): ?Issue
    {
        $query = Issue::query();

        return is_int($issue) || ctype_digit($issue)
            ? $query->find((int) $issue)
            : $query->where('fingerprint', $issue)->first();
    }

    /** $by: who did it, for the error's activity. */
    public function resolve(Issue $issue, ?object $by = null): Issue
    {
        return $this->workflow->status($issue, Issue::RESOLVED, $by);
    }

    /**
     * Resolved, but occurrences on the release running now don't reopen
     * it: the fix ships with the next one.
     */
    public function resolveInNextRelease(Issue $issue, ?object $by = null): Issue
    {
        return $this->workflow->status($issue, Issue::RESOLVED, $by, inNextRelease: true);
    }

    public function ignore(Issue $issue, ?object $by = null): Issue
    {
        return $this->workflow->status($issue, Issue::IGNORED, $by);
    }

    public function reopen(Issue $issue, ?object $by = null): Issue
    {
        return $this->workflow->status($issue, Issue::OPEN, $by);
    }

    public function status(Issue $issue, string $status, ?object $by = null): Issue
    {
        return $this->workflow->status($issue, $status, $by);
    }

    /** To one of the app's users, or to no one with null. */
    public function assign(Issue $issue, ?object $user, ?object $by = null): Issue
    {
        return $this->workflow->assign($issue, $user, $by);
    }

    /**
     * Quiet until a moment, or for a number of occurrences: then it opens
     * again, and notifies.
     */
    public function snooze(Issue $issue, ?Carbon $until = null, ?int $times = null, ?object $by = null): Issue
    {
        return $this->workflow->snooze($issue, $until, $times, $by);
    }

    public function comment(Issue $issue, string $body, ?object $by = null): ?Activity
    {
        return $this->workflow->comment($issue, $body, $by);
    }

    /** Moves the others into $into; errors like them are counted there from now on. */
    public function merge(Issue $into, Issue ...$others): Issue
    {
        return $this->workflow->merge($into, ...$others);
    }

    /**
     * The errors, most recently seen first, as a dashboard reads them:
     * fingerprint, exception, message, where, occurrences, first_seen,
     * last_seen, status, regressed and url.
     *
     * @return list<array{fingerprint: string, exception: string, message: string, where: string, occurrences: int, users: int, first_seen: string|null, last_seen: string|null, status: string, regressed: bool, snoozed: bool, assigned: string|null, url: string|null}>
     */
    public function feed(int $limit = 200, ?string $status = null): array
    {
        return array_values(Issue::query()
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderByDesc('last_seen_at')
            ->limit(max(1, min($limit, 1000)))
            ->get()
            ->map(fn (Issue $issue): array => [
                'fingerprint' => $issue->fingerprint,
                'exception' => $issue->shortException(),
                'message' => $issue->message,
                'where' => $issue->location(),
                'occurrences' => $issue->occurrences,
                'users' => (int) ($issue->users ?? 0),
                'first_seen' => $issue->first_seen_at?->toIso8601String(),
                'last_seen' => $issue->last_seen_at?->toIso8601String(),
                'status' => $issue->status,
                'regressed' => $issue->isRegression(),
                'snoozed' => $issue->isSnoozed(),
                'assigned' => $issue->assigned_name,
                'url' => self::url($issue),
            ])
            ->all());
    }

    /** Distinct errors seen since a moment, ignored ones left out. */
    public function countSince(Carbon $since): int
    {
        return Issue::query()->where('last_seen_at', '>=', $since)->where('status', '!=', Issue::IGNORED)->count();
    }

    /**
     * The errors seen since a moment, latest first, ignored ones left out.
     *
     * @return list<array{exception: string, message: string, where: string, occurrences: int, last_seen_at: string|null}>
     */
    public function recent(Carbon $since, int $limit = 5): array
    {
        return array_values(Issue::query()
            ->where('last_seen_at', '>=', $since)
            ->where('status', '!=', Issue::IGNORED)
            ->orderByDesc('last_seen_at')
            ->limit($limit)
            ->get()
            ->map(fn (Issue $issue): array => [
                'exception' => $issue->shortException(),
                'message' => $issue->message,
                'where' => $issue->location(),
                'occurrences' => $issue->occurrences,
                'last_seen_at' => $issue->last_seen_at?->toIso8601String(),
            ])
            ->all());
    }

    /** Writes the rate limit refused in the last hour. */
    public function dropped(): int
    {
        return $this->writer->dropped();
    }

    /**
     * In a test: an error of this class (or one the callback accepts) was
     * recorded. Errors waiting for the end of the request are written first.
     *
     * @param  class-string<Throwable>|(Closure(Issue): bool)  $exception
     * @param  (Closure(Issue): bool)|null  $callback
     */
    public function assertRecorded(string|Closure $exception, ?Closure $callback = null): void
    {
        $matching = $this->recorded($exception, $callback);

        PHPUnit::assertNotEmpty($matching, is_string($exception)
            ? "No [{$exception}] error was recorded.".$this->recordedList()
            : 'No error matching the callback was recorded.'.$this->recordedList());
    }

    /**
     * @param  class-string<Throwable>|(Closure(Issue): bool)  $exception
     * @param  (Closure(Issue): bool)|null  $callback
     */
    public function assertNotRecorded(string|Closure $exception, ?Closure $callback = null): void
    {
        $matching = $this->recorded($exception, $callback);

        PHPUnit::assertEmpty($matching, is_string($exception)
            ? "An unexpected [{$exception}] error was recorded: ".($matching[0]->message ?? '')
            : 'An unexpected error matching the callback was recorded: '.($matching[0]->message ?? ''));
    }

    public function assertNothingRecorded(): void
    {
        $this->flush();

        PHPUnit::assertSame(0, Issue::query()->count(), 'Errors were recorded.'.$this->recordedList());
    }

    /**
     * @param  class-string<Throwable>|(Closure(Issue): bool)  $exception
     * @param  (Closure(Issue): bool)|null  $callback
     * @return list<Issue>
     */
    private function recorded(string|Closure $exception, ?Closure $callback): array
    {
        $this->flush();

        if ($exception instanceof Closure) {
            [$exception, $callback] = [null, $exception];
        }

        return array_values(Issue::query()
            ->when($exception !== null, fn ($query) => $query->where('exception', ltrim((string) $exception, '\\')))
            ->get()
            ->filter(fn (Issue $issue): bool => $callback === null || $callback($issue) === true)
            ->all());
    }

    private function recordedList(): string
    {
        $issues = Issue::query()->latest('id')->limit(5)->get();

        return $issues->isEmpty() ? ' Nothing was.' : ' Recorded: '.$issues->map(fn (Issue $issue): string => $issue->exception.' ('.mb_strimwidth($issue->message, 0, 80, '…').')')->implode(', ').'.';
    }

    /** The issue's page, when the pages are registered. */
    public static function url(Issue $issue): ?string
    {
        return Route::has('errors.show') ? route('errors.show', $issue) : null;
    }
}
