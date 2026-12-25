<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Ruvelo\Errors\Models\Monitor;
use Ruvelo\Errors\Schema;

final class CronsController extends Controller
{
    public function index(): Response
    {
        $ready = Schema::has('error_monitors');
        $monitors = $ready ? Monitor::query()->orderBy('name')->get() : collect();
        $scheduler = $monitors->first(fn (Monitor $monitor): bool => $monitor->isScheduler());

        return response()->view('ruvelo-errors::crons', [
            'enabled' => (bool) config('errors.crons.enabled', false),
            'ready' => $ready,
            'scheduler' => $scheduler,
            'monitors' => $monitors->reject(fn (Monitor $monitor): bool => $monitor->isScheduler())
                ->sortBy(fn (Monitor $monitor): string => (in_array($monitor->status, ['missed', 'failed', 'stuck'], true) ? '0' : '1').$monitor->name)
                ->values(),
        ]);
    }
}
