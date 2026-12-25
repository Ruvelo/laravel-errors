@extends('ruvelo-errors::layout')

@section('title', 'All errors')

@section('content')
    @if ($dropped > 0)
        <p class="notice bad" role="alert">{{ number_format($dropped) }} {{ $dropped === 1 ? 'error was' : 'errors were' }} not written in the last hour: more than {{ config('errors.rate_limit') }} a minute came in. They're counted here, not below.</p>
    @endif

    @php($keep = array_filter(['q' => $search ?: null, 'sort' => $sort === 'last' ? null : $sort, 'period' => $period ?: null, 'environment' => $filters['environment'] ?? null, 'release' => $filters['release'] ?? null, 'tag' => collect($filters)->except(['environment', 'release'])->map(fn ($v, $k) => $k.':'.$v)->first(), 'assigned' => $mine ? 'me' : null]))
    <ul class="tabs" aria-label="Status">
        @foreach (['open' => 'Open', ...($workflow ? ['snoozed' => 'Snoozed'] : []), 'resolved' => 'Resolved', 'ignored' => 'Ignored', 'all' => 'All'] as $value => $label)
            <li><a href="{{ route('errors.index', ['status' => $value] + $keep) }}" @if ($status === $value) aria-current="page" @endif>{{ $label }} <span class="muted">{{ $value === 'all' ? array_sum($counts) : ($counts[$value] ?? 0) }}</span></a></li>
        @endforeach
    </ul>

    <div class="toolbar">
        <form method="get" action="{{ route('errors.index') }}" role="search" class="filters">
            <input type="hidden" name="status" value="{{ $status }}">
            @if ($sort !== 'last')<input type="hidden" name="sort" value="{{ $sort }}">@endif
            <input type="search" name="q" value="{{ $search }}" placeholder="Search errors, messages, files" aria-label="Search errors">
            <select name="period" aria-label="Seen in" onchange="this.form.submit()">
                <option value="">Any time</option>
                @foreach (['24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days'] as $value => $label)<option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>@endforeach
            </select>
            @foreach (['environment' => 'Any environment', 'release' => 'Any release'] as $key => $any)
                @if (count($options[$key] ?? []) > 1 || isset($filters[$key]))
                    <select name="{{ $key }}" aria-label="{{ ucfirst($key) }}" onchange="this.form.submit()">
                        <option value="">{{ $any }}</option>
                        @foreach ($options[$key] ?? [] as $value)<option value="{{ $value }}" @selected(($filters[$key] ?? null) === $value)>{{ $value }}</option>@endforeach
                    </select>
                @endif
            @endforeach
            @foreach (collect($filters)->except(['environment', 'release']) as $key => $value)
                <input type="hidden" name="tag" value="{{ $key }}:{{ $value }}">
                <a class="chip" href="{{ route('errors.index', ['status' => $status] + collect($keep)->except('tag')->all()) }}" title="Remove this filter">{{ $key }}: {{ $value }} ×</a>
            @endforeach
        </form>
        <span class="muted">
            Sort:
            <a href="{{ route('errors.index', ['status' => $status] + collect($keep)->except('sort')->all()) }}" @if ($sort === 'last') aria-current="true" @endif>latest</a> ·
            <a href="{{ route('errors.index', ['status' => $status, 'sort' => 'count'] + collect($keep)->except('sort')->all()) }}" @if ($sort === 'count') aria-current="true" @endif>most frequent</a>
            @if ($workflow && $me !== null) · <a href="{{ route('errors.index', ['status' => $status] + ($mine ? collect($keep)->except('assigned')->all() : ['assigned' => 'me'] + $keep)) }}" @if ($mine) aria-current="true" @endif>assigned to me</a>@endif
            @if ($tagged) · <a href="{{ route('errors.index', ['status' => $status, 'sort' => 'users'] + collect($keep)->except('sort')->all()) }}" @if ($sort === 'users') aria-current="true" @endif>most people</a>@endif
        </span>
    </div>

    <div class="list">
        @if ($issues->isEmpty())
            <p class="empty">{{ $search !== '' ? 'No error matches “'.$search.'”.' : ($filters !== [] || $period !== '' ? 'No error matches these filters.' : ($status === 'open' ? 'No open errors.' : 'Nothing here.')) }}</p>
        @else
            <div class="row head" aria-hidden="true"><span>Error</span><span class="trendcell">14 days</span><span class="count">Count</span><span class="seen">Last seen</span></div>
            @foreach ($issues as $issue)
                @php($series = $trends[$issue->id] ?? [])
                @php($peak = max(1, ...($series ?: [0])))
                <div class="item">
                @if ($workflow)<input type="checkbox" name="ids[]" value="{{ $issue->id }}" form="errors-bulk" aria-label="Select {{ $issue->shortException() }} #{{ $issue->id }}">@endif
                <a class="row" href="{{ route('errors.show', $issue) }}">
                    <span class="what">
                        <strong>{{ $issue->shortException() }}@if ($issue->isBrowser())<span class="badge browser">Browser</span>@endif @if ($issue->isRegression())<span class="badge regressed">Back again</span>@elseif ($issue->isSnoozed())<span class="badge ignored">Snoozed</span>@elseif ($issue->status !== 'open')<span class="badge {{ $issue->status }}">{{ ucfirst($issue->status) }}</span>@endif @if ($issue->assigned_name)<span class="assignee" title="Assigned to {{ $issue->assigned_name }}">{{ $issue->assigned_name }}</span>@endif</strong>
                        <span class="message">{{ $issue->message }}</span>
                        <span class="where">{{ $issue->location() }}</span>
                    </span>
                    <span class="spark trendcell" aria-label="{{ array_sum($series) }} in the last 14 days">@foreach ($series as $n)<i class="{{ $n === 0 ? 'zero' : '' }}" style="height: {{ $n === 0 ? 4 : max(12, (int) round($n / $peak * 100)) }}%"></i>@endforeach</span>
                    <span class="count">{{ number_format($issue->occurrences) }}@if (($issue->users ?? 0) > 0)<small>{{ number_format($issue->users) }} {{ $issue->users === 1 ? 'person' : 'people' }}</small>@endif</span>
                    <span class="seen"><time datetime="{{ $issue->last_seen_at?->toIso8601String() }}" title="{{ $issue->last_seen_at?->toDayDateTimeString() }}">{{ $issue->last_seen_at?->diffForHumans(short: true) }}</time></span>
                </a>
                </div>
            @endforeach
        @endif
    </div>

    @if ($workflow && $issues->isNotEmpty())
        <form method="post" action="{{ route('errors.bulk') }}" id="errors-bulk" class="bulk">
            @csrf
            <span class="muted">With the ticked errors:</span>
            <button type="submit" name="action" value="resolve" class="primary">Resolve</button>
            <button type="submit" name="action" value="ignore">Ignore</button>
            <button type="submit" name="action" value="merge" title="Into the one with the most occurrences">Merge</button>
        </form>
    @endif

    @if ($issues->hasPages())
        <nav class="pages" aria-label="Pages">
            <span>@if ($issues->previousPageUrl())<a href="{{ $issues->previousPageUrl() }}">← Newer</a>@endif</span>
            <span class="muted">Page {{ $issues->currentPage() }} of {{ $issues->lastPage() }}</span>
            <span>@if ($issues->nextPageUrl())<a href="{{ $issues->nextPageUrl() }}">Older →</a>@endif</span>
        </nav>
    @endif
@endsection
