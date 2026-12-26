<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/** An error assigned to someone in the app, or to no one when $assignee is null. */
final class IssueAssigned
{
    public function __construct(public readonly Issue $issue, public readonly ?object $assignee, public readonly ?object $by = null) {}
}
