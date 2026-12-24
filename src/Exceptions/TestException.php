<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Exceptions;

use RuntimeException;
use Ruvelo\Errors\Contracts\Fingerprinted;

/** Thrown by errors:test. Every test error is one error. */
final class TestException extends RuntimeException implements Fingerprinted
{
    public function fingerprint(): string
    {
        return 'ruvelo-errors:test';
    }
}
