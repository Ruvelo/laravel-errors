<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/** An error snoozed until a moment, or for a number of occurrences. */
final class IssueSnoozed
{
    public function __construct(public readonly Issue $issue, public readonly ?object $by = null) {}
}
