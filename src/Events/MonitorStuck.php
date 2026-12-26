<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Monitor;

/** A scheduled task has been running for longer than errors.crons.stuck_minutes. */
final class MonitorStuck
{
    public function __construct(public readonly Monitor $monitor) {}
}
