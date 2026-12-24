<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Exceptions;

use RuntimeException;
use Ruvelo\Errors\Capture\Fingerprint;
use Ruvelo\Errors\Contracts\Fingerprinted;

/**
 * A log message recorded as an error (errors.logs): Log::error('...') with
 * no exception. Its trace leads to the line that logged it. Messages are
 * grouped by their wording, with numbers, ids and quoted values taken out,
 * so two different messages logged from one method stay two errors.
 */
final class LoggedError extends RuntimeException implements Fingerprinted
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'notice' => 2, 'warning' => 3, 'error' => 4, 'critical' => 5, 'alert' => 6, 'emergency' => 7];

    public function __construct(public readonly string $level, string $message)
    {
        parent::__construct($message);
    }

    public static function severity(string $level): int
    {
        return self::LEVELS[strtolower($level)] ?? 4;
    }

    public function fingerprint(): string
    {
        return 'log|'.Fingerprint::normalise($this->getMessage());
    }
}
