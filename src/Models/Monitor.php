<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A scheduled task, watched: its last runs, how long they took, and when
 * it's due next. The row named schedule:run is the scheduler itself.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string|null $expression
 * @property string|null $status ok, failed, running, missed, skipped or stuck
 * @property Carbon|null $last_started_at
 * @property Carbon|null $last_finished_at
 * @property int|null $last_duration_ms
 * @property Carbon|null $next_due_at
 * @property int $failures Failed runs in a row
 * @property string|null $alerted What was last alerted and not yet over: missed, failed or stuck
 * @property list<array{at: string, status: string, ms?: int|null}>|null $runs The last runs, oldest first
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Monitor extends Model
{
    public const SCHEDULER = 'schedule:run';

    protected $table = 'error_monitors';

    protected $guarded = [];

    protected $casts = [
        'last_started_at' => 'datetime',
        'last_finished_at' => 'datetime',
        'last_duration_ms' => 'integer',
        'next_due_at' => 'datetime',
        'failures' => 'integer',
        'runs' => 'array',
    ];

    public function getConnectionName(): ?string
    {
        $connection = config('errors.connection');

        return is_string($connection) && $connection !== '' ? $connection : parent::getConnectionName();
    }

    public static function keyFor(string $name): string
    {
        return sha1($name);
    }

    public function isScheduler(): bool
    {
        return $this->key === self::keyFor(self::SCHEDULER);
    }

    /** "1.2 s", "3 min", as the page shows a run. */
    public static function duration(?int $ms): string
    {
        return match (true) {
            $ms === null => '',
            $ms < 1000 => $ms.' ms',
            $ms < 60_000 => round($ms / 1000, 1).' s',
            default => round($ms / 60_000, 1).' min',
        };
    }
}
