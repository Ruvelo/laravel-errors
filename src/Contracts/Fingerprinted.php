<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Contracts;

/**
 * An exception that says which errors it's the same as: every exception
 * returning the same string is one error.
 */
interface Fingerprinted
{
    public function fingerprint(): ?string;
}
