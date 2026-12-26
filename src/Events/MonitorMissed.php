<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Illuminate\Support\Carbon;
use Ruvelo\Errors\Models\Monitor;

/** A scheduled task was due and didn't start within errors.crons.grace_minutes. */
final class MonitorMissed
{
    public function __construct(public readonly Monitor $monitor, public readonly Carbon $due) {}
}
