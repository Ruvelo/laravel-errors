<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/** A resolved or ignored error opened again by hand (coming back on its own is IssueRegressed). */
final class IssueReopened
{
    public function __construct(public readonly Issue $issue, public readonly ?object $by = null) {}
}
