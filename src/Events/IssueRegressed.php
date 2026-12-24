<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/** A resolved error happened again, and is open once more. */
final class IssueRegressed
{
    public function __construct(public readonly Issue $issue) {}
}
