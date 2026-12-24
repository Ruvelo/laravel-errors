<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Ruvelo\Errors\Capture\Fingerprint;
use Ruvelo\Errors\Capture\Recorder;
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
    ) {}

    /**
     * Records an exception you caught, as report() would. Laravel's report()
     * already records it; this skips the rest of Laravel's reporting.
     */
    public function record(Throwable $e): void
    {
        $this->recorder->capture($e);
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

    public function resolve(Issue $issue): Issue
    {
        return $this->status($issue, Issue::RESOLVED);
    }

    public function ignore(Issue $issue): Issue
    {
        return $this->status($issue, Issue::IGNORED);
    }

    public function reopen(Issue $issue): Issue
    {
        return $this->status($issue, Issue::OPEN);
    }

    public function status(Issue $issue, string $status): Issue
    {
        if (! in_array($status, Issue::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown error status [{$status}].");
        }

        $issue->forceFill([
            'status' => $status,
            'resolved_at' => $status === Issue::RESOLVED ? Carbon::now() : null,
            'regressed_at' => $status === Issue::OPEN ? $issue->regressed_at : null,
            // Coming back after being resolved is news, even within the cooldown.
            'notified_at' => $status === Issue::RESOLVED ? null : $issue->notified_at,
        ])->save();

        return $issue;
    }

    /**
     * The errors, most recently seen first, as a dashboard reads them:
     * fingerprint, exception, message, where, occurrences, first_seen,
     * last_seen, status, regressed and url.
     *
     * @return list<array{fingerprint: string, exception: string, message: string, where: string, occurrences: int, first_seen: string|null, last_seen: string|null, status: string, regressed: bool, url: string|null}>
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
                'first_seen' => $issue->first_seen_at?->toIso8601String(),
                'last_seen' => $issue->last_seen_at?->toIso8601String(),
                'status' => $issue->status,
                'regressed' => $issue->isRegression(),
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

    /** The issue's page, when the pages are registered. */
    public static function url(Issue $issue): ?string
    {
        return Route::has('errors.show') ? route('errors.show', $issue) : null;
    }
}
