<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/** An error seen for the first time. */
final class IssueCreated
{
    public function __construct(public readonly Issue $issue) {}
}
