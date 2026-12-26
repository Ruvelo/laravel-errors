<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Events;

use Ruvelo\Errors\Models\Monitor;

/** A scheduled task that was missed, failing or stuck ran fine again. */
final class MonitorRecovered
{
    public function __construct(public readonly Monitor $monitor) {}
}
