<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a visitor wrote on the error page, about the error it showed.
 *
 * @property int $id
 * @property int $issue_id
 * @property string|null $name
 * @property string|null $email
 * @property string $comments
 * @property string|null $url
 * @property Carbon|null $created_at
 */
class Feedback extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'error_feedback';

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
}
