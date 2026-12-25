@extends('ruvelo-errors::layout')

@section('title', 'Crons')

@section('content')
    <h1>Crons</h1>

    @if (! $ready)
        <p class="notice">Run <code>php artisan migrate</code> to start watching the schedule.</p>
    @elseif (! $enabled)
        <p class="notice">Cron monitors are off. Set <code>ERRORS_CRONS=true</code> to watch every scheduled task.</p>
    @endif

    @if ($ready)
        @php($late = $scheduler === null || $scheduler->last_started_at === null || $scheduler->last_started_at->lt(now()->subMinutes(10)))
        <p class="{{ $late ? 'notice bad' : 'muted' }}" @if ($late) role="alert" @endif>
            @if ($scheduler?->last_started_at)
                The scheduler last ran {{ $scheduler->last_started_at->diffForHumans() }}.@if ($late) Is <code>schedule:run</code> still in the crontab? Missed tasks can only be noticed when it runs.@endif
            @else
                The scheduler hasn’t run since monitors were turned on. Add <code>* * * * * php artisan schedule:run</code> to the crontab.
            @endif
        </p>

        <div class="list">
            @if ($monitors->isEmpty())
                <p class="empty">No scheduled task has run yet.</p>
            @else
                <div class="row cron head" aria-hidden="true"><span>Task</span><span>Last runs</span><span class="count">Took</span><span class="seen">Next due</span></div>
                @foreach ($monitors as $monitor)
                    @php($bad = in_array($monitor->status, ['missed', 'failed', 'stuck'], true))
                    <div class="row cron">
                        <span class="what">
                            <strong>{{ $monitor->name }}@if ($monitor->status)<span class="badge {{ $bad ? 'bad' : ($monitor->status === 'ok' ? 'ok' : 'ignored') }}">{{ $monitor->status === 'ok' ? 'OK' : ucfirst($monitor->status) }}</span>@endif</strong>
                            <span class="where">{{ $monitor->expression }}@if ($monitor->last_started_at) · started {{ $monitor->last_started_at->diffForHumans() }}@endif @if ($monitor->failures > 1) · failed {{ $monitor->failures }} times in a row @endif</span>
                        </span>
                        <span class="runs" aria-label="Last runs">
                            @foreach (array_slice($monitor->runs ?? [], -30) as $run)<i class="{{ $run['status'] }}" title="{{ ucfirst($run['status']) }}, {{ \Illuminate\Support\Carbon::parse($run['at'])->toDayDateTimeString() }}{{ isset($run['ms']) ? ', '.\Ruvelo\Errors\Models\Monitor::duration($run['ms']) : '' }}"></i>@endforeach
                        </span>
                        <span class="count">{{ \Ruvelo\Errors\Models\Monitor::duration($monitor->last_duration_ms) ?: '—' }}</span>
                        <span class="seen">{{ $monitor->next_due_at?->diffForHumans() ?? '—' }}</span>
                    </div>
                @endforeach
            @endif
        </div>
    @endif
@endsection
