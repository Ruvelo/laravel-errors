<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Issue;

/**
 * An error marked resolved, by someone in the app ($by) or by code. With
 * $release, it was resolved in the release after that one.
 */
final class IssueResolved
{
    public function __construct(public readonly Issue $issue, public readonly ?object $by = null, public readonly ?string $release = null) {}
}
