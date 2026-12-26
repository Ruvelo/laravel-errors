<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/** A snoozed error happened after its snooze ran out, and is open and notifying again. */
final class IssueWoke
{
    public function __construct(public readonly Issue $issue) {}
}
