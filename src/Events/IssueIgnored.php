<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/** An error marked ignored: still counted, never notifying. */
final class IssueIgnored
{
    public function __construct(public readonly Issue $issue, public readonly ?object $by = null) {}
}
