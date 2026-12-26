@extends('ruvelo-errors::layout')

@section('title', __('ruvelo-errors::dashboard.crons'))

@section('content')
    <h1>{{ __('ruvelo-errors::dashboard.crons') }}</h1>

    @if (! $ready)
        <p class="notice">{!! __('ruvelo-errors::dashboard.crons_migrate') !!}</p>
    @elseif (! $enabled)
        <p class="notice">{!! __('ruvelo-errors::dashboard.crons_off') !!}</p>
    @endif

    @if ($ready)
        @php($late = $scheduler === null || $scheduler->last_started_at === null || $scheduler->last_started_at->lt(now()->subMinutes(10)))
        <p class="{{ $late ? 'notice bad' : 'muted' }}" @if ($late) role="alert" @endif>
            @if ($scheduler?->last_started_at)
                {{ __('ruvelo-errors::dashboard.scheduler_ran', ['when' => $scheduler->last_started_at->diffForHumans()]) }}@if ($late) {!! __('ruvelo-errors::dashboard.scheduler_late') !!}@endif
            @else
                {!! __('ruvelo-errors::dashboard.scheduler_never') !!}
            @endif
        </p>

        <div class="list">
            @if ($monitors->isEmpty())
                <p class="empty">{{ __('ruvelo-errors::dashboard.no_runs') }}</p>
            @else
                <div class="row cron head" aria-hidden="true"><span>{{ __('ruvelo-errors::dashboard.task') }}</span><span>{{ __('ruvelo-errors::dashboard.last_runs') }}</span><span class="count">{{ __('ruvelo-errors::dashboard.took') }}</span><span class="seen">{{ __('ruvelo-errors::dashboard.next_due') }}</span></div>
                @foreach ($monitors as $monitor)
                    @php($bad = in_array($monitor->status, ['missed', 'failed', 'stuck'], true))
                    <div class="row cron">
                        <span class="what">
                            <strong>{{ $monitor->name }}@if ($monitor->status)<span class="badge {{ $bad ? 'bad' : ($monitor->status === 'ok' ? 'ok' : 'ignored') }}">{{ ((array) __('ruvelo-errors::dashboard.monitor_statuses'))[$monitor->status] ?? ucfirst($monitor->status) }}</span>@endif</strong>
                            <span class="where">{{ $monitor->expression }}@if ($monitor->last_started_at) · {{ __('ruvelo-errors::dashboard.started', ['when' => $monitor->last_started_at->diffForHumans()]) }}@endif @if ($monitor->failures > 1) · {{ __('ruvelo-errors::dashboard.failed_in_a_row', ['count' => $monitor->failures]) }} @endif</span>
                        </span>
                        <span class="runs" aria-label="{{ __('ruvelo-errors::dashboard.last_runs') }}">
                            @foreach (array_slice($monitor->runs ?? [], -30) as $run)<i class="{{ $run['status'] }}" title="{{ ((array) __('ruvelo-errors::dashboard.run_statuses'))[$run['status']] ?? ucfirst($run['status']) }}, {{ \Illuminate\Support\Carbon::parse($run['at'])->toDayDateTimeString() }}{{ isset($run['ms']) ? ', '.\Ruvelo\Errors\Models\Monitor::duration($run['ms']) : '' }}"></i>@endforeach
                        </span>
                        <span class="count">{{ \Ruvelo\Errors\Models\Monitor::duration($monitor->last_duration_ms) ?: '—' }}</span>
                        <span class="seen">{{ $monitor->next_due_at?->diffForHumans() ?? '—' }}</span>
                    </div>
                @endforeach
            @endif
        </div>
    @endif
@endsection
