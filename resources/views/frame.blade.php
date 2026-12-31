@php($location = $frame['file'].($frame['line'] ? ':'.$frame['line'] : ''))
@php($local = $frame['app'] && ! str_starts_with($frame['file'], '/') && ! str_contains($frame['file'], '://'))
@php($editorUrl = $local ? \Ruvelo\Errors\Links::editor($frame['file'], $frame['line'] ?: null) : null)
@php($sourceUrl = $local ? \Ruvelo\Errors\Links::source($frame['file'], $frame['line'] ?: null, $release ?? null) : null)
@php($links = ($editorUrl || $sourceUrl) ? view('ruvelo-errors::links', ['editorUrl' => $editorUrl, 'sourceUrl' => $sourceUrl])->render() : '')
@if (isset($frame['code']))
    <details class="errors-frame errors-app" @if ($open) open @endif>
        <summary><span class="errors-fn">{{ $frame['function'] ?: '(main)' }}</span><span class="errors-loc">{{ $location }}</span>{!! $links !!}</summary>
        <pre class="errors-code">@foreach ($frame['code'] as $number => $text)<span @class(['errors-hit' => (int) $number === (int) $frame['line']])><b>{{ $number }}</b>{{ $text }}</span>@endforeach</pre>
    </details>
@else
    <div @class(['errors-frame', 'errors-app' => $frame['app'], 'errors-vendor' => ! $frame['app']])>
        <div class="errors-line"><span class="errors-fn">{{ $frame['function'] ?: '(main)' }}</span><span class="errors-loc">{{ $location }}</span>{!! $links !!}</div>
    </div>
@endif
