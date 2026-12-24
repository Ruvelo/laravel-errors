<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time an error happened, with what was going on.
 *
 * @phpstan-import-type Frame from \Ruvelo\Errors\Capture\StackTrace
 *
 * @property int $id
 * @property int $issue_id
 * @property string $exception
 * @property string $message
 * @property list<Frame> $trace
 * @property array<string, mixed>|null $request
 * @property array<string, mixed>|null $context
 * @property list<array{exception: string, message: string, where: string}>|null $previous
 * @property list<array{t: float, category: string, message: string, level: string, data?: array<string, scalar|null>}>|null $breadcrumbs
 * @property array<string, string>|null $tags
 * @property string|null $user_id
 * @property string|null $source
 * @property string|null $release
 * @property string|null $environment
 * @property string|null $php
 * @property string|null $laravel
 * @property Carbon|null $created_at
 */
class Occurrence extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'error_occurrences';

    protected $guarded = [];

    protected $casts = [
        'trace' => 'array',
        'request' => 'array',
        'context' => 'array',
        'previous' => 'array',
        'breadcrumbs' => 'array',
        'tags' => 'array',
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
