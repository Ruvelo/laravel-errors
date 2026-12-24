<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

use Illuminate\Support\Carbon;

/**
 * One error, read and cleaned, waiting to be written.
 *
 * @phpstan-import-type Frame from StackTrace
 *
 * @internal
 */
final class Report
{
    /**
     * @param  array<string, string>  $tags  What the occurrence is counted by: release, url, browser, user...
     * @param  array{exception: string, message: string, trace: list<Frame>, request: array<string, mixed>|null, context: array<string, mixed>|null, previous: list<array{exception: string, message: string, where: string}>|null, breadcrumbs: list<array<string, mixed>>|null, user_id: string|null, source: string|null, release: string|null, environment: string|null, php: string, laravel: string}  $occurrence
     */
    public function __construct(
        public readonly string $fingerprint,
        public readonly string $exception,
        public readonly string $message,
        public readonly ?string $file,
        public readonly ?int $line,
        public readonly array $occurrence,
        public readonly Carbon $at,
        public int $count = 1,
        public readonly array $tags = [],
    ) {}
}
