<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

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
 * @property string|null $last_release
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

    /** The class without its namespace: QueryException. */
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
