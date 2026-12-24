<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Ruvelo\Errors\Capture\Report;
use Ruvelo\Errors\Events\IssueCreated;
use Ruvelo\Errors\Events\IssueRegressed;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;
use Throwable;

/**
 * Writes a Report: the issue's counts, its day's count, and the occurrence.
 * A new issue, or a resolved one coming back, fires an event and notifies.
 *
 * @internal
 */
final class Writer
{
    private const DROPPED_KEY = 'ruvelo-errors:dropped';

    /** @var array<string, bool> Columns and tables added after 1.0, once looked for */
    private array $schema = [];

    /** At most this many values a tag keeps per error; users are counted up to USERS. */
    private const TAG_VALUES = 100;

    public const USERS = 10000;

    public function __construct(
        private readonly Cache $cache,
        private readonly Dispatcher $events,
        private readonly Notifier $notifier,
    ) {}

    public function write(Report $report): void
    {
        if (! $this->allowed()) {
            return;
        }

        try {
            [$issue, $change] = $this->issue($report);

            $this->countDay($issue, $report);

            if ($change !== 'ignored') {
                $this->occurrence($issue, $report);
            }
        } catch (Throwable $e) {
            $this->log('Ruvelo Errors could not record an error', $report, $e);

            return;
        }

        // The breakdown is extra: the error, its occurrence and its alert never wait on it.
        try {
            $this->countTags($issue, $report);
        } catch (Throwable $e) {
            $this->log('Ruvelo Errors could not count an error\'s tags', $report, $e);
        }

        try {
            if ($change === 'created') {
                $this->events->dispatch(new IssueCreated($issue));
                $this->notifier->notify($issue, 'new');
            } elseif ($change === 'regressed') {
                $this->events->dispatch(new IssueRegressed($issue));
                $this->notifier->notify($issue, 'regression');
            }
        } catch (Throwable $e) {
            $this->log('Ruvelo Errors could not send its notification', $report, $e);
        }
    }

    /** Writes refused this hour by the rate limit, for the pages to show. */
    public function dropped(): int
    {
        try {
            return (int) $this->cache->get(self::DROPPED_KEY, 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * At most `errors.rate_limit` writes a minute. If the cache can't say,
     * the write goes ahead.
     */
    private function allowed(): bool
    {
        $limit = (int) config('errors.rate_limit', 300);

        if ($limit <= 0) {
            return true;
        }

        try {
            $key = 'ruvelo-errors:writes:'.intdiv(time(), 60);
            $this->cache->add($key, 0, 120);

            if ((int) $this->cache->increment($key) <= $limit) {
                return true;
            }

            $this->cache->add(self::DROPPED_KEY, 0, 3600);
            $this->cache->increment(self::DROPPED_KEY);

            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * An ignored error is only counted: its message stays, and no occurrence
     * is kept.
     *
     * @return array{Issue, 'created'|'regressed'|'seen'|'ignored'}
     */
    private function issue(Report $report): array
    {
        $issue = Issue::query()->where('fingerprint', $report->fingerprint)->first();

        if ($issue === null) {
            try {
                $issue = Issue::query()->create([
                    'fingerprint' => $report->fingerprint,
                    'exception' => $report->exception,
                    'message' => $report->message,
                    'file' => $report->file,
                    'line' => $report->line,
                    'status' => Issue::OPEN,
                    'occurrences' => $report->count,
                    'first_seen_at' => $report->at,
                    'last_seen_at' => $report->at,
                    'last_release' => $report->occurrence['release'],
                ]);

                return [$issue, 'created'];
            } catch (QueryException $e) {
                // Another request created it a moment ago.
                $issue = Issue::query()->where('fingerprint', $report->fingerprint)->first() ?? throw $e;
            }
        }

        $query = Issue::query()->whereKey($issue->getKey());

        if ($issue->status === Issue::IGNORED) {
            $query->clone()->update(['last_seen_at' => $report->at, 'updated_at' => Carbon::now()]);
            $query->clone()->increment('occurrences', $report->count);

            return [$issue->refresh(), 'ignored'];
        }

        $regressed = $issue->status === Issue::RESOLVED;

        $updates = [
            'message' => $report->message,
            'file' => $report->file,
            'line' => $report->line,
            'last_seen_at' => $report->at,
            'last_release' => $report->occurrence['release'] ?? $issue->last_release,
            'updated_at' => Carbon::now(),
        ];

        if ($regressed) {
            $updates += ['status' => Issue::OPEN, 'regressed_at' => $report->at, 'resolved_at' => null];
        }

        if ($regressed) {
            // Only one request gets to say it came back.
            $regressed = $query->clone()->where('status', Issue::RESOLVED)->update($updates) > 0;
        }

        if (! $regressed) {
            unset($updates['status'], $updates['regressed_at'], $updates['resolved_at']);
            $query->clone()->update($updates);
        }

        $query->clone()->increment('occurrences', $report->count);

        return [$issue->refresh(), $regressed ? 'regressed' : 'seen'];
    }

    private function countDay(Issue $issue, Report $report): void
    {
        $db = $this->db($issue);
        $day = $report->at->toDateString();

        $updated = $db->table('error_counts')
            ->where('issue_id', $issue->id)
            ->where('day', $day)
            ->increment('count', $report->count);

        if ($updated > 0) {
            return;
        }

        try {
            $db->table('error_counts')->insert(['issue_id' => $issue->id, 'day' => $day, 'count' => $report->count]);
        } catch (QueryException) {
            $db->table('error_counts')->where('issue_id', $issue->id)->where('day', $day)->increment('count', $report->count);
        }
    }

    private function occurrence(Issue $issue, Report $report): void
    {
        $occurrence = $report->occurrence + ['tags' => $report->tags === [] ? null : $report->tags];

        // Added after 1.0: written once their migrations have run.
        foreach (['previous', 'breadcrumbs', 'tags'] as $column) {
            if (! $this->has($issue, 'error_occurrences', $column)) {
                unset($occurrence[$column]);
            }
        }

        Occurrence::query()->create(['issue_id' => $issue->id, 'created_at' => $report->at] + $occurrence);

        $keep = max(1, (int) config('errors.occurrences_per_issue', 20));

        $old = Occurrence::query()
            ->where('issue_id', $issue->id)
            ->orderByDesc('id')
            ->skip($keep)
            ->take(100)
            ->pluck('id');

        if ($old->isNotEmpty()) {
            Occurrence::query()->whereKey($old->all())->delete();
        }
    }

    private function has(Issue $issue, string $table, ?string $column = null): bool
    {
        $schema = $issue->getConnection()->getSchemaBuilder();

        return $this->schema[$table.'.'.$column] ??= $column === null ? $schema->hasTable($table) : $schema->hasColumn($table, $column);
    }

    /**
     * Counts the occurrence under each of its tags. A value new to the error
     * is added while the tag has fewer than TAG_VALUES; a new user also adds
     * to the error's count of people it hit.
     */
    private function countTags(Issue $issue, Report $report): void
    {
        if ($report->tags === [] || ! $this->has($issue, 'error_tags')) {
            return;
        }

        $db = $this->db($issue);

        foreach ($report->tags as $key => $value) {
            $row = $db->table('error_tags')->where('issue_id', $issue->id)->where('key', $key)->where('value', $value);

            if ($row->clone()->increment('count', $report->count, ['last_seen_at' => $report->at]) > 0) {
                continue;
            }

            $limit = $key === 'user' ? self::USERS : self::TAG_VALUES;

            if ($db->table('error_tags')->where('issue_id', $issue->id)->where('key', $key)->count() >= $limit) {
                continue;
            }

            try {
                $db->table('error_tags')->insert(['issue_id' => $issue->id, 'key' => $key, 'value' => $value, 'count' => $report->count, 'last_seen_at' => $report->at]);
            } catch (QueryException) {
                $row->clone()->increment('count', $report->count, ['last_seen_at' => $report->at]);

                continue;
            }

            if ($key === 'user' && $this->has($issue, 'error_issues', 'users')) {
                Issue::query()->whereKey($issue->getKey())->increment('users');
            }
        }
    }

    private function db(Issue $issue): ConnectionInterface
    {
        return $issue->getConnection();
    }

    private function log(string $message, Report $report, Throwable $e): void
    {
        try {
            Log::warning($message, [
                'error' => $report->exception.': '.mb_strimwidth($report->message, 0, 300, '…'),
                'reason' => $e::class.': '.mb_strimwidth($e->getMessage(), 0, 300, '…'),
            ]);
        } catch (Throwable) {
            // Nowhere left to say it.
        }
    }
}
