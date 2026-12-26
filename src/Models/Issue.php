<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Ruvelo\Errors\Schema;

/**
 * One error: every occurrence with the same fingerprint.
 *
 * @property int $id
 * @property string $fingerprint
 * @property string $exception
 * @property string $message
 * @property string|null $file
 * @property int|null $line
 * @property string $status open, resolved or ignored
 * @property int $occurrences
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $regressed_at
 * @property Carbon|null $notified_at
 * @property int $users People it hit, when signed in (from 1.2)
 * @property string|null $last_release
 * @property string|null $assigned_to The app's user id it's assigned to (from 1.3)
 * @property string|null $assigned_name
 * @property Carbon|null $snoozed_until Snoozed until then (from 1.3)
 * @property int|null $snooze_left Snoozed for this many more occurrences (from 1.3)
 * @property string|null $resolved_release Resolved in the release after this one: occurrences on it don't reopen it (from 1.3)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Issue extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    public const IGNORED = 'ignored';

    public const STATUSES = [self::OPEN, self::RESOLVED, self::IGNORED];

    protected $table = 'error_issues';

    protected $guarded = [];

    protected $casts = [
        'line' => 'integer',
        'occurrences' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
        'regressed_at' => 'datetime',
        'notified_at' => 'datetime',
        'users' => 'integer',
        'snoozed_until' => 'datetime',
        'snooze_left' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        $connection = config('errors.connection');

        return is_string($connection) && $connection !== '' ? $connection : parent::getConnectionName();
    }

    /** @return HasMany<Occurrence, $this> */
    public function occurrenceRecords(): HasMany
    {
        return $this->hasMany(Occurrence::class, 'issue_id');
    }

    /**
     * How the error's occurrences split by each tag, the most common values
     * first: release, url, browser, os, device, environment and your own.
     * Users are counted, not listed.
     *
     * @return array<string, list<array{value: string, count: int, share: float}>>
     */
    public function breakdown(int $top = 5): array
    {
        try {
            $rows = $this->getConnection()->table('error_tags')
                ->where('issue_id', $this->id)
                ->where('key', '!=', 'user')
                ->orderByDesc('count')
                ->get(['key', 'value', 'count']);
        } catch (\Throwable) {
            return [];
        }

        $groups = [];

        foreach ($rows as $row) {
            $groups[(string) $row->key][] = ['value' => (string) $row->value, 'count' => (int) $row->count];
        }

        $order = ['release', 'environment', 'url', 'browser', 'os', 'device'];
        uksort($groups, fn (string $a, string $b): int => [array_search($a, $order, true) === false ? 99 : array_search($a, $order, true), $a] <=> [array_search($b, $order, true) === false ? 99 : array_search($b, $order, true), $b]);

        return array_map(function (array $values) use ($top): array {
            $total = max(1, array_sum(array_column($values, 'count')));

            return array_map(fn (array $value): array => $value + ['share' => round($value['count'] / $total * 100, 1)], array_slice($values, 0, $top));
        }, $groups);
    }

    /** @return HasMany<Activity, $this> */
    public function activity(): HasMany
    {
        return $this->hasMany(Activity::class, 'issue_id');
    }

    /** Open, but snoozed: for a while, or for a number of occurrences. */
    public function isSnoozed(): bool
    {
        return $this->isOpen() && (($this->snoozed_until !== null && $this->snoozed_until->isFuture()) || ($this->snooze_left ?? 0) > 0);
    }

    /** "for 24 hours", "until it happens 100 more times", as the page says it. */
    public function snoozeText(): string
    {
        if (($this->snooze_left ?? 0) > 0) {
            return (string) trans_choice('ruvelo-errors::dashboard.snooze_times', (int) $this->snooze_left, ['count' => number_format((int) $this->snooze_left)]);
        }

        return $this->snoozed_until === null ? '' : (string) __('ruvelo-errors::dashboard.snooze_until', ['date' => $this->snoozed_until->toDayDateTimeString()]);
    }

    /** The class without its namespace: QueryException. */
    /** The error a fingerprint is grouped under, including one merged into another. */
    public static function forFingerprint(string $fingerprint): ?self
    {
        $issue = self::query()->where('fingerprint', $fingerprint)->first();

        if ($issue !== null || ! Schema::has('error_aliases')) {
            return $issue;
        }

        $id = self::query()->getConnection()->table('error_aliases')->where('fingerprint', $fingerprint)->value('issue_id');

        return $id === null ? null : self::query()->whereKey($id)->first();
    }

    /** @return HasMany<Feedback, $this> */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class, 'issue_id')->orderByDesc('id');
    }

    /** Sent by a page's script (errors.browser), not thrown by PHP. */
    public function isBrowser(): bool
    {
        return str_starts_with($this->exception, 'Browser\\');
    }

    public function shortException(): string
    {
        return class_basename($this->exception);
    }

    /** file:line, or the file alone for a Blade view. */
    public function location(): string
    {
        if ($this->file === null || $this->file === '') {
            return '';
        }

        return $this->line ? $this->file.':'.$this->line : $this->file;
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** Came back after it was resolved, and still open. */
    public function isRegression(): bool
    {
        return $this->isOpen() && $this->regressed_at !== null;
    }

    /**
     * Occurrences a day, oldest first, for the last $days days.
     *
     * @return array<string, int> Y-m-d => count
     */
    public function daily(int $days = 14): array
    {
        $from = Carbon::today()->subDays($days - 1);

        $counts = $this->getConnection()->table('error_counts')
            ->where('issue_id', $this->id)
            ->where('day', '>=', $from->toDateString())
            ->pluck('count', 'day');

        $series = [];

        for ($day = $from->copy(); $day->lte(Carbon::today()); $day->addDay()) {
            $key = $day->toDateString();
            $series[$key] = 0;

            foreach ($counts as $date => $count) {
                if (str_starts_with((string) $date, $key)) {
                    $series[$key] = (int) $count;
                }
            }
        }

        return $series;
    }
}
