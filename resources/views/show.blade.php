@extends('ruvelo-errors::layout')

@section('title', $issue->shortException())

@section('content')
    <p class="errors-muted"><a href="{{ route('errors.index') }}">{{ __('ruvelo-errors::dashboard.back') }}</a></p>

    {{-- The headline is what went wrong: the message's first line; the whole of it, when longer, is in the box below. --}}
    @php($message = trim((string) $issue->message))
    @php($headline = trim(strtok($message, "\n") ?: $message))
    @php($headline = mb_strlen($headline) > 100 ? rtrim(preg_replace('/\s+\S*$/u', '', mb_substr($headline, 0, 100)) ?: mb_substr($headline, 0, 99), ' ,.:;(').'…' : $headline)
    {{-- Where in the code: the first function of your app, as Sentry's "culprit". --}}
    @php($trace = $occurrence?->trace ?? [])
    @php($culprit = collect($trace)->filter(fn ($frame) => $frame['app'])->merge($trace)->first(fn ($frame) => ($frame['function'] ?? '') !== '' && ! in_array($frame['function'], ['require', 'require_once', 'include', 'include_once'], true))['function'] ?? '')
    <p class="errors-eyebrow"><span class="errors-type">{{ $issue->shortException() }}</span>@if ($culprit !== '') {!! __('ruvelo-errors::dashboard.in_function', ['function' => '<code>'.e(rtrim($culprit, '()').'()').'</code>']) !!}@endif @if ($issue->isBrowser())<span class="errors-badge errors-browser">{{ __('ruvelo-errors::dashboard.browser') }}</span>@endif @if ($issue->isRegression())<span class="errors-badge errors-regressed">{{ __('ruvelo-errors::dashboard.back_again') }}</span>@elseif ($issue->isSnoozed())<span class="errors-badge errors-ignored">{{ __('ruvelo-errors::dashboard.statuses.snoozed') }}</span>@elseif ($issue->status !== 'open')<span class="errors-badge errors-{{ $issue->status }}">{{ __('ruvelo-errors::dashboard.statuses.'.$issue->status) }}</span>@endif</p>
    <h1 class="errors-title">{{ $headline !== '' ? $headline : $issue->shortException() }}</h1>
    <p class="errors-muted errors-mono">{{ implode(' · ', array_filter([$issue->exception !== $issue->shortException() ? $issue->exception : '', $issue->location()])) }}</p>
    @if ($headline !== $message)<div class="errors-message-box">{{ $message }}</div>@endif
    @if ($issue->status === 'resolved' && $issue->resolved_at)
        <p class="errors-status errors-resolved">{{ __('ruvelo-errors::dashboard.status_note.resolved', ['date' => $issue->resolved_at->toDayDateTimeString()]) }}</p>
    @elseif ($issue->status === 'ignored')
        <p class="errors-status errors-ignored">{{ __('ruvelo-errors::dashboard.status_note.ignored') }}</p>
    @elseif ($issue->isRegression() && $issue->regressed_at)
        <p class="errors-status errors-regressed">{{ __('ruvelo-errors::dashboard.status_note.back_again', ['date' => $issue->regressed_at->toDayDateTimeString()]) }}</p>
    @endif
    @if ($workflow && ($issue->assigned_name || $issue->isSnoozed() || ($issue->status === 'resolved' && $issue->resolved_release)))
        <p class="errors-muted errors-state">
            @if ($issue->assigned_name)<span>{!! __('ruvelo-errors::dashboard.assigned_to', ['name' => '<strong>'.e($issue->assigned_name).'</strong>']) !!}</span>@endif
            @if ($issue->isSnoozed())<span>{{ __('ruvelo-errors::dashboard.snoozed_when', ['when' => $issue->snoozeText()]) }}</span>@endif
            @if ($issue->status === 'resolved' && $issue->resolved_release)<span>{!! __('ruvelo-errors::dashboard.resolved_after', ['release' => '<span class="errors-mono">'.e($issue->resolved_release).'</span>']) !!}</span>@endif
        </p>
    @endif

    @php($markdown = \Ruvelo\Errors\Links::markdown($issue, $occurrence))
    @php($newIssue = \Ruvelo\Errors\Links::newIssue($issue, $occurrence))
    <div class="errors-actions">
        @foreach (['resolved' => __('ruvelo-errors::dashboard.resolve'), 'next' => __('ruvelo-errors::dashboard.resolve_next'), 'ignored' => __('ruvelo-errors::dashboard.ignore'), 'open' => __('ruvelo-errors::dashboard.reopen')] as $value => $label)
            @continue($issue->status === $value || ($value === 'next' && ($issue->status === 'resolved' || ! $workflow || $release === null)) || ($value === 'open' && $issue->status === 'open' && ! $issue->isSnoozed()))
            <form method="post" action="{{ route('errors.status', $issue) }}">
                @csrf
                <input type="hidden" name="status" value="{{ $value === 'next' ? 'resolved' : $value }}">
                @if ($value === 'next')<input type="hidden" name="next" value="1">@endif
                <button type="submit" @class(['errors-primary' => $value === 'resolved']) @if ($value === 'next') title="{{ __('ruvelo-errors::dashboard.resolve_next_title', ['release' => $release]) }}" @endif>{{ $label }}</button>
            </form>
        @endforeach
        @if ($workflow)
            <form method="post" action="{{ route('errors.snooze', $issue) }}" class="errors-snooze">
                @csrf
                <select name="for" aria-label="{{ __('ruvelo-errors::dashboard.snooze_for') }}">
                    <option value="1h">{{ __('ruvelo-errors::dashboard.snooze_options.1h') }}</option><option value="24h" selected>{{ __('ruvelo-errors::dashboard.snooze_options.24h') }}</option><option value="7d">{{ __('ruvelo-errors::dashboard.snooze_options.7d') }}</option>
                    <option value="10">{{ __('ruvelo-errors::dashboard.snooze_options.10') }}</option><option value="100">{{ __('ruvelo-errors::dashboard.snooze_options.100') }}</option><option value="1000">{{ __('ruvelo-errors::dashboard.snooze_options.1000') }}</option>
                </select>
                <button type="submit">{{ __('ruvelo-errors::dashboard.snooze') }}</button>
            </form>
            @if ($me !== null && $issue->assigned_to !== $me)
                <form method="post" action="{{ route('errors.assign', $issue) }}">@csrf<input type="hidden" name="to" value="me"><button type="submit">{{ __('ruvelo-errors::dashboard.assign_to_me') }}</button></form>
            @elseif ($issue->assigned_to !== null)
                <form method="post" action="{{ route('errors.assign', $issue) }}">@csrf<input type="hidden" name="to" value="nobody"><button type="submit">{{ __('ruvelo-errors::dashboard.unassign') }}</button></form>
            @endif
        @endif
        <button type="button" data-copy="errors-markdown">{{ __('ruvelo-errors::dashboard.copy_markdown') }}</button>
        @if ($newIssue)<a class="errors-button" href="{{ $newIssue }}" target="_blank" rel="noopener noreferrer">{{ __('ruvelo-errors::dashboard.create_issue') }}</a>@endif
    </div>
    <textarea id="errors-markdown" class="errors-visually-hidden" readonly tabindex="-1" aria-hidden="true">{{ $markdown }}</textarea>
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var source = document.getElementById(button.dataset.copy), label = button.textContent;
                var done = function () { button.textContent = @js(__('ruvelo-errors::dashboard.copied')); setTimeout(function () { button.textContent = label; }, 1500); };
                if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(source.value).then(done); return; }
                source.select(); document.execCommand('copy'); done();
            });
        });
    </script>

    <dl class="errors-facts">
        <div><dt>{{ __('ruvelo-errors::dashboard.occurrences') }}</dt><dd>{{ number_format($issue->occurrences) }}</dd></div>
        @if (($issue->users ?? 0) > 0)<div><dt>{{ __('ruvelo-errors::dashboard.people_label') }}</dt><dd>{{ number_format($issue->users) }}{{ $issue->users >= \Ruvelo\Errors\Writer::USERS ? '+' : '' }}</dd></div>@endif
        <div><dt>{{ __('ruvelo-errors::dashboard.first_seen') }}</dt><dd><time datetime="{{ $issue->first_seen_at?->toIso8601String() }}">{{ $issue->first_seen_at?->translatedFormat('j M Y') }}</time><small>{{ $issue->first_seen_at?->isoFormat('LT') }}</small></dd></div>
        <div><dt>{{ __('ruvelo-errors::dashboard.last_seen') }}</dt><dd><time datetime="{{ $issue->last_seen_at?->toIso8601String() }}">{{ $issue->last_seen_at?->translatedFormat('j M Y') }}</time><small>{{ $issue->last_seen_at?->isoFormat('LT') }} · {{ $issue->last_seen_at?->diffForHumans() }}</small></dd></div>
        @if ($issue->last_release)<div><dt>{{ __('ruvelo-errors::dashboard.last_release') }}</dt><dd class="errors-mono">{{ $issue->last_release }}</dd></div>@endif
    </dl>

    <h2>{{ __('ruvelo-errors::dashboard.last_30_days') }}</h2>
    @if (array_sum($trend) === 0)
        <p class="errors-muted">{{ __('ruvelo-errors::dashboard.none_in_30_days') }}</p>
    @else
    @php($peak = max(1, ...array_values($trend)))
    <div class="errors-trend" role="img" aria-label="{{ __('ruvelo-errors::dashboard.occurrences_in_30_days', ['count' => array_sum($trend)]) }}">
        @foreach ($trend as $day => $n)<i class="{{ $n === 0 ? 'errors-zero errors-p-4' : 'errors-p-'.max(8, (int) round($n / $peak * 100)) }}" title="{{ $day }}: {{ $n }}"></i>@endforeach
    </div>
    @endif

    @if ($breakdown !== [])
        <h2>{{ __('ruvelo-errors::dashboard.breakdown') }}</h2>
        <div class="errors-breakdown">
            @foreach ($breakdown as $key => $values)
                <div>
                    <h3>{{ ((array) __('ruvelo-errors::dashboard.tags'))[$key] ?? $key }}</h3>
                    @foreach ($values as $item)
                        <a href="{{ route('errors.index', ['status' => 'all'] + (in_array($key, ['environment', 'release'], true) ? [$key => $item['value']] : ['tag' => $key.':'.$item['value']])) }}" title="{{ __('ruvelo-errors::dashboard.all_with', ['key' => $key, 'value' => $item['value']]) }}"><span>{{ $item['value'] }}</span><span class="errors-pct">{{ $item['share'] }}%</span><i class="errors-p-{{ min(100, max(0, (int) round($item['share']))) }}"></i></a>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif

    @if ($occurrence)
        <h2>{{ __('ruvelo-errors::dashboard.occurrence') }} <span class="errors-muted">· {{ $occurrence->created_at?->toDayDateTimeString() }}</span></h2>
        @php($context = array_filter([isset($occurrence->request['method']) ? $occurrence->request['method'].' '.($occurrence->request['url'] ?? '') : $occurrence->source, $occurrence->user_id ? __('ruvelo-errors::dashboard.user_id', ['id' => $occurrence->user_id]) : null]))
        @if ($context !== [])<p class="errors-context errors-mono">{{ implode(' · ', $context) }}</p>@endif
        @if ($occurrences->count() > 1)
            <div class="errors-occurrences" aria-label="{{ __('ruvelo-errors::dashboard.latest_occurrences') }}">
                @foreach ($occurrences as $item)
                    <a href="{{ route('errors.show', [$issue, 'occurrence' => $item->id]) }}" @if ($item->is($occurrence)) aria-current="true" @endif>{{ $item->created_at?->format('M j, H:i:s') }}</a>
                @endforeach
            </div>
        @endif

        @if ($occurrence->message !== $issue->message)
            <div class="errors-message-box">{{ $occurrence->message }}</div>
        @endif

        @if (! empty($occurrence->previous))
            <h2>{{ __('ruvelo-errors::dashboard.caused_by') }}</h2>
            <ol class="errors-chain">
                @foreach ($occurrence->previous as $cause)
                    <li><span class="errors-mono">{{ $cause['exception'] }}</span>@if (($cause['where'] ?? '') !== '')<span class="errors-muted errors-mono"> · {{ $cause['where'] }}</span>@endif @if ($cause['message'] !== $occurrence->message)<div class="errors-message-box">{{ $cause['message'] }}</div>@endif</li>
                @endforeach
            </ol>
        @endif

        <h2>{{ __('ruvelo-errors::dashboard.stack_trace') }}</h2>
        @php($frames = $occurrence->trace ?? [])
        @if ($frames === [])<p class="errors-muted">{{ __('ruvelo-errors::dashboard.'.($issue->isBrowser() ? 'no_trace_browser' : 'no_trace')) }}</p>@endif
        @php($groups = [])
        @foreach ($frames as $frame)
            @php($last = array_key_last($groups))
            @if ($last !== null && ! $frame['app'] && ! $groups[$last]['app'])
                @php($groups[$last]['frames'][] = $frame)
            @else
                @php($groups[] = ['app' => (bool) $frame['app'], 'frames' => [$frame]])
            @endif
        @endforeach
        @php($opened = false)
        <div class="errors-frames">
            @foreach ($groups as $group)
                @if ($group['app'])
                    @foreach ($group['frames'] as $frame)
                        @include('ruvelo-errors::frame', ['frame' => $frame, 'open' => isset($frame['code']) && ! $opened, 'release' => $occurrence->release])
                        @php($opened = $opened || isset($frame['code']))
                    @endforeach
                @else
                    <details class="errors-vendor-group" @if ($loop->first) open @endif>
                        <summary>{{ trans_choice('ruvelo-errors::dashboard.vendor_frames', count($group['frames'])) }}</summary>
                        @foreach ($group['frames'] as $frame)
                            @include('ruvelo-errors::frame', ['frame' => $frame, 'open' => false, 'release' => $occurrence->release])
                        @endforeach
                    </details>
                @endif
            @endforeach
        </div>

        @if (! empty($occurrence->breadcrumbs))
            <h2>{{ __('ruvelo-errors::dashboard.breadcrumbs') }} <span class="errors-muted">· {{ __('ruvelo-errors::dashboard.what_happened_before') }}</span></h2>
            <table class="errors-crumbs">
                @foreach ($occurrence->breadcrumbs as $crumb)
                    <tr class="errors-{{ $crumb['level'] ?? 'info' }}">
                        <td class="errors-t">{{ number_format($crumb['t'] ?? 0, abs($crumb['t'] ?? 0) < 10 ? 1 : 0) }} ms</td>
                        <td class="errors-c"><span>{{ $crumb['category'] ?? '' }}</span></td>
                        <td class="errors-m">{{ $crumb['message'] ?? '' }}@if (! empty($crumb['data']))<span class="errors-d"> · {{ collect($crumb['data'])->map(fn ($v, $k) => $k.'='.(is_bool($v) ? var_export($v, true) : $v))->implode(' ') }}</span>@endif</td>
                    </tr>
                @endforeach
                <tr><td class="errors-t">0 ms</td><td class="errors-c"><span>error</span></td><td class="errors-m">{{ $issue->shortException() }}</td></tr>
            </table>
        @endif

        <h2>{{ __('ruvelo-errors::dashboard.details') }}</h2>
        <table class="errors-kv">
            @foreach (array_filter([
                __('ruvelo-errors::dashboard.detail.exception') => $occurrence->exception !== $issue->exception ? __('ruvelo-errors::dashboard.detail.wrapping', ['exception' => $occurrence->exception]) : null,
                __('ruvelo-errors::dashboard.detail.request') => isset($occurrence->request['method']) ? $occurrence->request['method'].' '.($occurrence->request['url'] ?? '') : null,
                __('ruvelo-errors::dashboard.detail.route') => $occurrence->request['route'] ?? null,
                __('ruvelo-errors::dashboard.detail.ran_from') => $occurrence->source,
                __('ruvelo-errors::dashboard.detail.user') => $occurrence->user_id,
                __('ruvelo-errors::dashboard.detail.ip') => $occurrence->request['ip'] ?? null,
                __('ruvelo-errors::dashboard.detail.release') => $occurrence->release,
                __('ruvelo-errors::dashboard.detail.environment') => $occurrence->environment,
                __('ruvelo-errors::dashboard.detail.browser') => $occurrence->tags['browser'] ?? null,
                __('ruvelo-errors::dashboard.detail.system') => trim(($occurrence->tags['os'] ?? '').' · '.($occurrence->tags['device'] ?? ''), ' ·') ?: null,
                __('ruvelo-errors::dashboard.detail.versions') => 'PHP '.$occurrence->php.' · Laravel '.$occurrence->laravel,
            ], fn ($value) => $value !== null && $value !== '') as $label => $value)
                <tr><th scope="row">{{ $label }}</th><td>{{ $value }}</td></tr>
            @endforeach
            @foreach (($occurrence->request['headers'] ?? []) as $name => $value)
                <tr><th scope="row">{{ $name }}</th><td>{{ $value }}</td></tr>
            @endforeach
        </table>

        @if (! empty($occurrence->request['body']))
            <h2>{{ __('ruvelo-errors::dashboard.request_body') }}</h2>
            <table class="errors-kv">
                @foreach ((array) $occurrence->request['body'] as $key => $value)
                    <tr><th scope="row">{{ $key }}</th><td>{{ is_scalar($value) || $value === null ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</td></tr>
                @endforeach
            </table>
        @endif

        @if (! empty($occurrence->context))
            <h2>{{ __('ruvelo-errors::dashboard.context') }}</h2>
            <table class="errors-kv">
                @foreach ($occurrence->context as $key => $value)
                    <tr><th scope="row">{{ $key }}</th><td>{{ is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</td></tr>
                @endforeach
            </table>
        @endif
    @endif

    @if ($feedback->isNotEmpty())
        <h2 id="feedback">{{ __('ruvelo-errors::dashboard.feedback') }} <span class="errors-muted">· {{ $feedback->count() >= 50 ? __('ruvelo-errors::dashboard.feedback_last') : __('ruvelo-errors::dashboard.feedback_count', ['count' => $feedback->count()]) }}</span></h2>
        <ol class="errors-activity errors-feedback">
            @foreach ($feedback as $entry)
                <li class="errors-comment">
                    <span class="errors-who">{{ $entry->name ?: __('ruvelo-errors::dashboard.someone') }}</span>@if ($entry->email) <a class="errors-muted" href="mailto:{{ $entry->email }}">{{ $entry->email }}</a>@endif
                    <time class="errors-muted" datetime="{{ $entry->created_at?->toIso8601String() }}" title="{{ $entry->created_at?->toDayDateTimeString() }}">{{ $entry->created_at?->diffForHumans() }}</time>
                    @if ($entry->url)<span class="errors-muted errors-mono">{{ $entry->url }}</span>@endif
                    <div class="errors-body">{{ $entry->comments }}</div>
                </li>
            @endforeach
        </ol>
    @endif

    @if ($workflow)
        <h2 id="activity">{{ __('ruvelo-errors::dashboard.activity') }}</h2>
        <ol class="errors-activity">
            @foreach ($activity as $entry)
                <li @class(['errors-comment' => $entry->type === 'comment'])>
                    <span class="errors-who">{{ $entry->user_name ?? __('ruvelo-errors::dashboard.'.($entry->type === 'comment' ? 'someone' : 'errors')) }}</span>
                    <time class="errors-muted" datetime="{{ $entry->created_at?->toIso8601String() }}" title="{{ $entry->created_at?->toDayDateTimeString() }}">{{ $entry->created_at?->diffForHumans() }}</time>
                    @if ($entry->type === 'comment')<div class="errors-body">{{ $entry->body }}</div>@else<div class="errors-what">{{ $entry->describe() }}</div>@endif
                </li>
            @endforeach
            <li class="errors-first errors-muted">{{ __('ruvelo-errors::dashboard.first_seen_on', ['date' => $issue->first_seen_at?->toDayDateTimeString()]) }}</li>
        </ol>
        <form method="post" action="{{ route('errors.comment', $issue) }}" class="errors-comment-form">
            @csrf
            <textarea name="body" rows="3" maxlength="5000" required placeholder="{{ __('ruvelo-errors::dashboard.comment_placeholder') }}" aria-label="{{ __('ruvelo-errors::dashboard.comment') }}"></textarea>
            <button type="submit">{{ __('ruvelo-errors::dashboard.comment') }}</button>
        </form>
        <form method="post" action="{{ route('errors.merge', $issue) }}" class="errors-merge-form">
            @csrf
            <label class="errors-muted">{{ __('ruvelo-errors::dashboard.merge_into') }} <input type="number" name="into" min="1" required placeholder="#" aria-label="{{ __('ruvelo-errors::dashboard.merge_into_label') }}"></label>
            <button type="submit">{{ __('ruvelo-errors::dashboard.merge') }}</button>
        </form>
    @endif
@endsection
