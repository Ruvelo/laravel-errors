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
        $t = fn (string $key, array $replace = []): string => (string) __('ruvelo-errors::dashboard.log.'.$key, $replace);

        return match ($this->type) {
            'resolved' => $this->body === null ? $t('resolved') : $t('resolved_after', ['release' => $this->body]),
            'ignored' => $t('ignored'),
            'reopened' => $t('reopened'),
            'regressed' => $this->body === null ? $t('regressed') : $t('regressed_on', ['release' => $this->body]),
            'assigned' => $t('assigned', ['name' => $this->body ?? $t('someone')]),
            'unassigned' => $t('unassigned'),
            'snoozed' => $t('snoozed', ['when' => $this->body ?? '']),
            'woke' => $t('woke', ['reason' => $this->body ?? $t('happened_again')]),
            'merged' => $t('merged', ['what' => $this->body ?? $t('another_error')]),
            'alert' => $t('alert', ['what' => $this->body ?? '']),
            default => (string) $this->body,
        };
    }
}
