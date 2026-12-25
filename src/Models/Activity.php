<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What was said and done about an error: a comment, or a change of status,
 * assignee or snooze, by someone or by the error itself (it came back).
 *
 * @property int $id
 * @property int $issue_id
 * @property string $type comment, resolved, ignored, reopened, regressed, assigned, unassigned, snoozed, woke or merged
 * @property string|null $user_id
 * @property string|null $user_name
 * @property string|null $body
 * @property Carbon|null $created_at
 */
class Activity extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'error_activity';

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        $connection = config('errors.connection');

        return is_string($connection) && $connection !== '' ? $connection : parent::getConnectionName();
    }

    /** @return BelongsTo<Issue, $this> */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'issue_id');
    }

    /** "Resolved in the next release", "Assigned to Ana", as the page shows it. */
    public function describe(): string
    {
        return match ($this->type) {
            'resolved' => $this->body === null ? 'Resolved' : 'Resolved, in the release after '.$this->body,
            'ignored' => 'Ignored',
            'reopened' => 'Reopened',
            'regressed' => 'Came back'.($this->body === null ? '' : ' on release '.$this->body),
            'assigned' => 'Assigned to '.($this->body ?? 'someone'),
            'unassigned' => 'Unassigned',
            'snoozed' => 'Snoozed '.($this->body ?? ''),
            'woke' => 'Woke from its snooze: '.($this->body ?? 'it happened again'),
            'merged' => 'Merged in '.($this->body ?? 'another error'),
            'alert' => 'Alert: '.($this->body ?? ''),
            default => (string) $this->body,
        };
    }
}
