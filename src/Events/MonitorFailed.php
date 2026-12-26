<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Monitor;

/** A scheduled task failed errors.crons.failures times in a row ($failures is the count). */
final class MonitorFailed
{
    public function __construct(public readonly Monitor $monitor, public readonly int $failures) {}
}
