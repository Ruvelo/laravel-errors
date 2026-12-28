@extends('ruvelo-errors::layout')

@section('title', __('ruvelo-errors::dashboard.all_errors'))

@section('content')
    @if ($dropped > 0)
        <p class="errors-notice errors-bad" role="alert">{{ trans_choice('ruvelo-errors::dashboard.dropped', $dropped, ['count' => number_format($dropped), 'limit' => config('errors.rate_limit')]) }}</p>
    @endif

    @php($keep = array_filter(['q' => $search ?: null, 'sort' => $sort === 'last' ? null : $sort, 'period' => $period ?: null, 'environment' => $filters['environment'] ?? null, 'release' => $filters['release'] ?? null, 'tag' => collect($filters)->except(['environment', 'release'])->map(fn ($v, $k) => $k.':'.$v)->first(), 'assigned' => $mine ? 'me' : null]))
    <ul class="errors-tabs" aria-label="{{ __('ruvelo-errors::dashboard.status') }}">
        @foreach (['open', ...($workflow ? ['snoozed'] : []), 'resolved', 'ignored', 'all'] as $value)
            <li><a href="{{ route('errors.index', ['status' => $value] + $keep) }}" @if ($status === $value) aria-current="page" @endif>{{ __('ruvelo-errors::dashboard.statuses.'.$value) }} <span class="errors-muted">{{ $value === 'all' ? array_sum($counts) : ($counts[$value] ?? 0) }}</span></a></li>
        @endforeach
    </ul>

    <div class="errors-toolbar">
        <form method="get" action="{{ route('errors.index') }}" role="search" class="errors-filters">
            <input type="hidden" name="status" value="{{ $status }}">
            @if ($sort !== 'last')<input type="hidden" name="sort" value="{{ $sort }}">@endif
            <input type="search" name="q" value="{{ $search }}" placeholder="{{ __('ruvelo-errors::dashboard.search_placeholder') }}" aria-label="{{ __('ruvelo-errors::dashboard.search_label') }}">
            <select name="period" aria-label="{{ __('ruvelo-errors::dashboard.seen_in') }}" data-submit>
                <option value="">{{ __('ruvelo-errors::dashboard.any_time') }}</option>
                @foreach (['24h', '7d', '30d'] as $value)<option value="{{ $value }}" @selected($period === $value)>{{ __('ruvelo-errors::dashboard.periods.'.$value) }}</option>@endforeach
            </select>
            @foreach (['environment' => __('ruvelo-errors::dashboard.any_environment'), 'release' => __('ruvelo-errors::dashboard.any_release')] as $key => $any)
                @if (count($options[$key] ?? []) > 1 || isset($filters[$key]))
                    <select name="{{ $key }}" aria-label="{{ __('ruvelo-errors::dashboard.'.$key) }}" data-submit>
                        <option value="">{{ $any }}</option>
                        @foreach ($options[$key] ?? [] as $value)<option value="{{ $value }}" @selected(($filters[$key] ?? null) === $value)>{{ $value }}</option>@endforeach
                    </select>
                @endif
            @endforeach
            @foreach (collect($filters)->except(['environment', 'release']) as $key => $value)
                <input type="hidden" name="tag" value="{{ $key }}:{{ $value }}">
                <a class="errors-chip" href="{{ route('errors.index', ['status' => $status] + collect($keep)->except('tag')->all()) }}" title="{{ __('ruvelo-errors::dashboard.remove_filter') }}">{{ $key }}: {{ $value }} ×</a>
            @endforeach
        </form>
        <span class="errors-muted">
            {{ __('ruvelo-errors::dashboard.sort') }}
            <a href="{{ route('errors.index', ['status' => $status] + collect($keep)->except('sort')->all()) }}" @if ($sort === 'last') aria-current="true" @endif>{{ __('ruvelo-errors::dashboard.latest') }}</a> ·
            <a href="{{ route('errors.index', ['status' => $status, 'sort' => 'count'] + collect($keep)->except('sort')->all()) }}" @if ($sort === 'count') aria-current="true" @endif>{{ __('ruvelo-errors::dashboard.most_frequent') }}</a>
            @if ($workflow && $me !== null) · <a href="{{ route('errors.index', ['status' => $status] + ($mine ? collect($keep)->except('assigned')->all() : ['assigned' => 'me'] + $keep)) }}" @if ($mine) aria-current="true" @endif>{{ __('ruvelo-errors::dashboard.assigned_to_me') }}</a>@endif
            @if ($tagged) · <a href="{{ route('errors.index', ['status' => $status, 'sort' => 'users'] + collect($keep)->except('sort')->all()) }}" @if ($sort === 'users') aria-current="true" @endif>{{ __('ruvelo-errors::dashboard.most_people') }}</a>@endif
        </span>
    </div>

    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.querySelectorAll('select[data-submit]').forEach(function (select) {
            select.addEventListener('change', function () { select.form.submit(); });
        });
    </script>

    <div class="errors-list">
        @if ($issues->isEmpty())
            <p class="errors-empty">{{ $search !== '' ? __('ruvelo-errors::dashboard.no_match_search', ['search' => $search]) : __('ruvelo-errors::dashboard.'.($filters !== [] || $period !== '' ? 'no_match_filters' : ($status === 'open' ? 'no_open' : 'nothing_here'))) }}</p>
        @else
            <div class="errors-row errors-head" aria-hidden="true"><span>{{ __('ruvelo-errors::dashboard.error') }}</span><span class="errors-trendcell">{{ __('ruvelo-errors::dashboard.days_14') }}</span><span class="errors-count">{{ __('ruvelo-errors::dashboard.count') }}</span><span class="errors-seen">{{ __('ruvelo-errors::dashboard.last_seen') }}</span></div>
            @foreach ($issues as $issue)
                @php($series = $trends[$issue->id] ?? [])
                @php($peak = max(1, ...($series ?: [0])))
                <div class="errors-item">
                @if ($workflow)<input type="checkbox" name="ids[]" value="{{ $issue->id }}" form="errors-bulk" aria-label="{{ __('ruvelo-errors::dashboard.select', ['error' => $issue->shortException(), 'id' => $issue->id]) }}">@endif
                <a class="errors-row" href="{{ route('errors.show', $issue) }}">
                    <span class="errors-what">
                        <strong>{{ $issue->shortException() }}@if ($issue->isBrowser())<span class="errors-badge errors-browser">{{ __('ruvelo-errors::dashboard.browser') }}</span>@endif @if ($issue->isRegression())<span class="errors-badge errors-regressed">{{ __('ruvelo-errors::dashboard.back_again') }}</span>@elseif ($issue->isSnoozed())<span class="errors-badge errors-ignored">{{ __('ruvelo-errors::dashboard.statuses.snoozed') }}</span>@elseif ($issue->status !== 'open')<span class="errors-badge errors-{{ $issue->status }}">{{ __('ruvelo-errors::dashboard.statuses.'.$issue->status) }}</span>@endif @if ($issue->assigned_name)<span class="errors-assignee" title="{{ __('ruvelo-errors::dashboard.assigned_to', ['name' => $issue->assigned_name]) }}">{{ $issue->assigned_name }}</span>@endif</strong>
                        <span class="errors-message">{{ $issue->message }}</span>
                        <span class="errors-where">{{ $issue->location() }}</span>
                    </span>
                    <span class="errors-spark errors-trendcell" aria-label="{{ __('ruvelo-errors::dashboard.in_last_14_days', ['count' => array_sum($series)]) }}">@foreach ($series as $n)<i class="{{ $n === 0 ? 'errors-zero errors-p-4' : 'errors-p-'.max(12, (int) round($n / $peak * 100)) }}"></i>@endforeach</span>
                    <span class="errors-count">{{ number_format($issue->occurrences) }}@if (($issue->users ?? 0) > 0)<small>{{ trans_choice('ruvelo-errors::dashboard.people', $issue->users, ['count' => number_format($issue->users)]) }}</small>@endif</span>
                    <span class="errors-seen"><time datetime="{{ $issue->last_seen_at?->toIso8601String() }}" title="{{ $issue->last_seen_at?->toDayDateTimeString() }}">{{ $issue->last_seen_at?->diffForHumans(short: true) }}</time></span>
                </a>
                </div>
            @endforeach
        @endif
    </div>

    @if ($workflow && $issues->isNotEmpty())
        <form method="post" action="{{ route('errors.bulk') }}" id="errors-bulk" class="errors-bulk">
            @csrf
            <span class="errors-muted">{{ __('ruvelo-errors::dashboard.with_ticked') }}</span>
            <button type="submit" name="action" value="resolve" class="errors-primary">{{ __('ruvelo-errors::dashboard.resolve') }}</button>
            <button type="submit" name="action" value="ignore">{{ __('ruvelo-errors::dashboard.ignore') }}</button>
            <button type="submit" name="action" value="merge" title="{{ __('ruvelo-errors::dashboard.merge_title') }}">{{ __('ruvelo-errors::dashboard.merge') }}</button>
        </form>
    @endif

    @if ($issues->hasPages())
        <nav class="errors-pages" aria-label="{{ __('ruvelo-errors::dashboard.pages') }}">
            <span>@if ($issues->previousPageUrl())<a href="{{ $issues->previousPageUrl() }}">{{ __('ruvelo-errors::dashboard.newer') }}</a>@endif</span>
            <span class="errors-muted">{{ __('ruvelo-errors::dashboard.page_of', ['page' => $issues->currentPage(), 'pages' => $issues->lastPage()]) }}</span>
            <span>@if ($issues->nextPageUrl())<a href="{{ $issues->nextPageUrl() }}">{{ __('ruvelo-errors::dashboard.older') }}</a>@endif</span>
        </nav>
    @endif
@endsection
