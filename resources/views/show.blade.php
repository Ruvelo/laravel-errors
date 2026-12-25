@extends('ruvelo-errors::layout')

@section('title', $issue->shortException())

@section('content')
    <p class="muted"><a href="{{ route('errors.index') }}">← All errors</a></p>

    <h1>{{ $issue->shortException() }}@if ($issue->isBrowser())<span class="badge browser">Browser</span>@endif @if ($issue->isRegression())<span class="badge regressed">Back again</span>@elseif ($issue->isSnoozed())<span class="badge ignored">Snoozed</span>@elseif ($issue->status !== 'open')<span class="badge {{ $issue->status }}">{{ ucfirst($issue->status) }}</span>@endif</h1>
    <p class="muted mono">{{ $issue->exception }}@if ($issue->location() !== '') · {{ $issue->location() }}@endif</p>
    <div class="message-box">{{ $issue->message }}</div>
    @if ($workflow && ($issue->assigned_name || $issue->isSnoozed() || ($issue->status === 'resolved' && $issue->resolved_release)))
        <p class="muted state">
            @if ($issue->assigned_name)<span>Assigned to <strong>{{ $issue->assigned_name }}</strong></span>@endif
            @if ($issue->isSnoozed())<span>Snoozed {{ $issue->snoozeText() }}</span>@endif
            @if ($issue->status === 'resolved' && $issue->resolved_release)<span>Resolved in the release after <span class="mono">{{ $issue->resolved_release }}</span></span>@endif
        </p>
    @endif

    @php($markdown = \Ruvelo\Errors\Links::markdown($issue, $occurrence))
    @php($newIssue = \Ruvelo\Errors\Links::newIssue($issue, $occurrence))
    <div class="actions">
        @foreach (['resolved' => 'Resolve', 'next' => 'Resolve in next release', 'ignored' => 'Ignore', 'open' => 'Reopen'] as $value => $label)
            @continue($issue->status === $value || ($value === 'next' && ($issue->status === 'resolved' || ! $workflow || $release === null)) || ($value === 'open' && $issue->status === 'open' && ! $issue->isSnoozed()))
            <form method="post" action="{{ route('errors.status', $issue) }}">
                @csrf
                <input type="hidden" name="status" value="{{ $value === 'next' ? 'resolved' : $value }}">
                @if ($value === 'next')<input type="hidden" name="next" value="1">@endif
                <button type="submit" @class(['primary' => $value === 'resolved']) @if ($value === 'next') title="Occurrences on {{ $release }} don’t reopen it: the fix ships with the next release" @endif>{{ $label }}</button>
            </form>
        @endforeach
        @if ($workflow)
            <form method="post" action="{{ route('errors.snooze', $issue) }}" class="snooze">
                @csrf
                <select name="for" aria-label="Snooze for">
                    <option value="1h">1 hour</option><option value="24h" selected>24 hours</option><option value="7d">7 days</option>
                    <option value="10">10 more times</option><option value="100">100 more times</option><option value="1000">1,000 more times</option>
                </select>
                <button type="submit">Snooze</button>
            </form>
            @if ($me !== null && $issue->assigned_to !== $me)
                <form method="post" action="{{ route('errors.assign', $issue) }}">@csrf<input type="hidden" name="to" value="me"><button type="submit">Assign to me</button></form>
            @elseif ($issue->assigned_to !== null)
                <form method="post" action="{{ route('errors.assign', $issue) }}">@csrf<input type="hidden" name="to" value="nobody"><button type="submit">Unassign</button></form>
            @endif
        @endif
        <button type="button" data-copy="errors-markdown">Copy as Markdown</button>
        @if ($newIssue)<a class="button" href="{{ $newIssue }}" target="_blank" rel="noopener noreferrer">Create issue</a>@endif
    </div>
    <textarea id="errors-markdown" class="visually-hidden" readonly tabindex="-1" aria-hidden="true">{{ $markdown }}</textarea>
    <script @if (class_exists(\Illuminate\Support\Facades\Vite::class) && \Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var source = document.getElementById(button.dataset.copy), label = button.textContent;
                var done = function () { button.textContent = 'Copied'; setTimeout(function () { button.textContent = label; }, 1500); };
                if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(source.value).then(done); return; }
                source.select(); document.execCommand('copy'); done();
            });
        });
    </script>

    <dl class="facts">
        <div><dt>Occurrences</dt><dd>{{ number_format($issue->occurrences) }}</dd></div>
        @if (($issue->users ?? 0) > 0)<div><dt>People</dt><dd>{{ number_format($issue->users) }}{{ $issue->users >= \Ruvelo\Errors\Writer::USERS ? '+' : '' }}</dd></div>@endif
        <div><dt>First seen</dt><dd><time datetime="{{ $issue->first_seen_at?->toIso8601String() }}">{{ $issue->first_seen_at?->toDayDateTimeString() }}</time></dd></div>
        <div><dt>Last seen</dt><dd><time datetime="{{ $issue->last_seen_at?->toIso8601String() }}">{{ $issue->last_seen_at?->diffForHumans() }}</time></dd></div>
        @if ($issue->last_release)<div><dt>Last release</dt><dd class="mono">{{ $issue->last_release }}</dd></div>@endif
        @if ($issue->regressed_at)<div><dt>Came back</dt><dd>{{ $issue->regressed_at->toDayDateTimeString() }}</dd></div>@endif
        @if ($issue->resolved_at)<div><dt>Resolved</dt><dd>{{ $issue->resolved_at->toDayDateTimeString() }}</dd></div>@endif
    </dl>

    <h2>Last 30 days</h2>
    @php($peak = max(1, ...array_values($trend)))
    <div class="trend" role="img" aria-label="{{ array_sum($trend) }} occurrences in the last 30 days">
        @foreach ($trend as $day => $n)<i class="{{ $n === 0 ? 'zero' : '' }}" style="height: {{ $n === 0 ? 4 : max(8, (int) round($n / $peak * 100)) }}%" title="{{ $day }}: {{ $n }}"></i>@endforeach
    </div>

    @if ($breakdown !== [])
        <h2>Breakdown</h2>
        <div class="breakdown">
            @foreach ($breakdown as $key => $values)
                <div>
                    <h3>{{ ['url' => 'URL', 'os' => 'System'][$key] ?? $key }}</h3>
                    @foreach ($values as $item)
                        <a href="{{ route('errors.index', ['status' => 'all'] + (in_array($key, ['environment', 'release'], true) ? [$key => $item['value']] : ['tag' => $key.':'.$item['value']])) }}" title="All errors with {{ $key }} {{ $item['value'] }}"><span>{{ $item['value'] }}</span><span class="pct">{{ $item['share'] }}%</span><i style="width: {{ $item['share'] }}%"></i></a>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif

    @if ($occurrence)
        <h2>Occurrence <span class="muted">· {{ $occurrence->created_at?->toDayDateTimeString() }}</span></h2>
        @if ($occurrences->count() > 1)
            <div class="occurrences" aria-label="Latest occurrences">
                @foreach ($occurrences as $item)
                    <a href="{{ route('errors.show', [$issue, 'occurrence' => $item->id]) }}" @if ($item->is($occurrence)) aria-current="true" @endif>{{ $item->created_at?->format('M j, H:i:s') }}</a>
                @endforeach
            </div>
        @endif

        @if ($occurrence->message !== $issue->message)
            <div class="message-box">{{ $occurrence->message }}</div>
        @endif

        @if (! empty($occurrence->previous))
            <h2>Caused by</h2>
            <ol class="chain">
                @foreach ($occurrence->previous as $cause)
                    <li><span class="mono">{{ $cause['exception'] }}</span>@if (($cause['where'] ?? '') !== '')<span class="muted mono"> · {{ $cause['where'] }}</span>@endif @if ($cause['message'] !== $occurrence->message)<div class="message-box">{{ $cause['message'] }}</div>@endif</li>
                @endforeach
            </ol>
        @endif

        <h2>Stack trace</h2>
        @php($frames = $occurrence->trace ?? [])
        @if ($frames === [])<p class="muted">None was sent{{ $issue->isBrowser() ? ': a rejection with something other than an Error has no stack' : '' }}.</p>@endif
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
        <div class="frames">
            @foreach ($groups as $group)
                @if ($group['app'])
                    @foreach ($group['frames'] as $frame)
                        @include('ruvelo-errors::frame', ['frame' => $frame, 'open' => isset($frame['code']) && ! $opened, 'release' => $occurrence->release])
                        @php($opened = $opened || isset($frame['code']))
                    @endforeach
                @else
                    <details class="vendor-group" @if ($loop->first) open @endif>
                        <summary>{{ count($group['frames']) }} {{ count($group['frames']) === 1 ? 'frame' : 'frames' }} in the framework and packages</summary>
                        @foreach ($group['frames'] as $frame)
                            @include('ruvelo-errors::frame', ['frame' => $frame, 'open' => false, 'release' => $occurrence->release])
                        @endforeach
                    </details>
                @endif
            @endforeach
        </div>

        @if (! empty($occurrence->breadcrumbs))
            <h2>Breadcrumbs <span class="muted">· what happened before</span></h2>
            <table class="crumbs">
                @foreach ($occurrence->breadcrumbs as $crumb)
                    <tr class="{{ $crumb['level'] ?? 'info' }}">
                        <td class="t">{{ number_format($crumb['t'] ?? 0, abs($crumb['t'] ?? 0) < 10 ? 1 : 0) }} ms</td>
                        <td class="c"><span>{{ $crumb['category'] ?? '' }}</span></td>
                        <td class="m">{{ $crumb['message'] ?? '' }}@if (! empty($crumb['data']))<span class="d"> · {{ collect($crumb['data'])->map(fn ($v, $k) => $k.'='.(is_bool($v) ? var_export($v, true) : $v))->implode(' ') }}</span>@endif</td>
                    </tr>
                @endforeach
                <tr><td class="t">0 ms</td><td class="c"><span>error</span></td><td class="m">{{ $issue->shortException() }}</td></tr>
            </table>
        @endif

        <h2>Details</h2>
        <table class="kv">
            @foreach (array_filter([
                'Exception' => $occurrence->exception !== $issue->exception ? $occurrence->exception.' (wrapping it)' : null,
                'Request' => isset($occurrence->request['method']) ? $occurrence->request['method'].' '.($occurrence->request['url'] ?? '') : null,
                'Route' => $occurrence->request['route'] ?? null,
                'Ran from' => $occurrence->source,
                'User' => $occurrence->user_id,
                'IP' => $occurrence->request['ip'] ?? null,
                'Release' => $occurrence->release,
                'Environment' => $occurrence->environment,
                'Browser' => $occurrence->tags['browser'] ?? null,
                'System' => trim(($occurrence->tags['os'] ?? '').' · '.($occurrence->tags['device'] ?? ''), ' ·') ?: null,
                'Versions' => 'PHP '.$occurrence->php.' · Laravel '.$occurrence->laravel,
            ], fn ($value) => $value !== null && $value !== '') as $label => $value)
                <tr><th scope="row">{{ $label }}</th><td>{{ $value }}</td></tr>
            @endforeach
            @foreach (($occurrence->request['headers'] ?? []) as $name => $value)
                <tr><th scope="row">{{ $name }}</th><td>{{ $value }}</td></tr>
            @endforeach
        </table>

        @if (! empty($occurrence->request['body']))
            <h2>Request body</h2>
            <table class="kv">
                @foreach ((array) $occurrence->request['body'] as $key => $value)
                    <tr><th scope="row">{{ $key }}</th><td>{{ is_scalar($value) || $value === null ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</td></tr>
                @endforeach
            </table>
        @endif

        @if (! empty($occurrence->context))
            <h2>Context</h2>
            <table class="kv">
                @foreach ($occurrence->context as $key => $value)
                    <tr><th scope="row">{{ $key }}</th><td>{{ is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</td></tr>
                @endforeach
            </table>
        @endif
    @endif

    @if ($feedback->isNotEmpty())
        <h2 id="feedback">Feedback <span class="muted">· {{ $feedback->count() >= 50 ? 'the last 50' : $feedback->count() }} from people who saw it</span></h2>
        <ol class="activity feedback">
            @foreach ($feedback as $entry)
                <li class="comment">
                    <span class="who">{{ $entry->name ?: 'Someone' }}</span>@if ($entry->email) <a class="muted" href="mailto:{{ $entry->email }}">{{ $entry->email }}</a>@endif
                    <time class="muted" datetime="{{ $entry->created_at?->toIso8601String() }}" title="{{ $entry->created_at?->toDayDateTimeString() }}">{{ $entry->created_at?->diffForHumans() }}</time>
                    @if ($entry->url)<span class="muted mono">{{ $entry->url }}</span>@endif
                    <div class="body">{{ $entry->comments }}</div>
                </li>
            @endforeach
        </ol>
    @endif

    @if ($workflow)
        <h2 id="activity">Activity</h2>
        <ol class="activity">
            @foreach ($activity as $entry)
                <li @class(['comment' => $entry->type === 'comment'])>
                    <span class="who">{{ $entry->user_name ?? ($entry->type === 'comment' ? 'Someone' : 'Errors') }}</span>
                    <time class="muted" datetime="{{ $entry->created_at?->toIso8601String() }}" title="{{ $entry->created_at?->toDayDateTimeString() }}">{{ $entry->created_at?->diffForHumans() }}</time>
                    @if ($entry->type === 'comment')<div class="body">{{ $entry->body }}</div>@else<div class="what">{{ $entry->describe() }}</div>@endif
                </li>
            @endforeach
            <li class="first muted">First seen {{ $issue->first_seen_at?->toDayDateTimeString() }}</li>
        </ol>
        <form method="post" action="{{ route('errors.comment', $issue) }}" class="comment-form">
            @csrf
            <textarea name="body" rows="3" maxlength="5000" required placeholder="Add a comment: what you found, what you tried" aria-label="Comment"></textarea>
            <button type="submit">Comment</button>
        </form>
        <form method="post" action="{{ route('errors.merge', $issue) }}" class="merge-form">
            @csrf
            <label class="muted">Same bug as another error? Merge it into <input type="number" name="into" min="1" required placeholder="#" aria-label="The error to merge it into"></label>
            <button type="submit">Merge</button>
        </form>
    @endif
@endsection
