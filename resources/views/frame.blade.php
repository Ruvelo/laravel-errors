@php($location = $frame['file'].($frame['line'] ? ':'.$frame['line'] : ''))
@php($local = $frame['app'] && ! str_starts_with($frame['file'], '/') && ! str_contains($frame['file'], '://'))
@php($editorUrl = $local ? \Ruvelo\Errors\Links::editor($frame['file'], $frame['line'] ?: null) : null)
@php($sourceUrl = $local ? \Ruvelo\Errors\Links::source($frame['file'], $frame['line'] ?: null, $release ?? null) : null)
@php($links = ($editorUrl || $sourceUrl) ? view('ruvelo-errors::links', ['editorUrl' => $editorUrl, 'sourceUrl' => $sourceUrl])->render() : '')
@if (isset($frame['code']))
    <details class="frame app" @if ($open) open @endif>
        <summary><span class="fn">{{ $frame['function'] ?: '(main)' }}</span><span class="loc">{{ $location }}</span>{!! $links !!}</summary>
        <pre class="code">@foreach ($frame['code'] as $number => $text)<span @class(['hit' => (int) $number === (int) $frame['line']])><b>{{ $number }}</b>{{ $text }}</span>@endforeach</pre>
    </details>
@else
    <div @class(['frame', 'app' => $frame['app'], 'vendor' => ! $frame['app']])>
        <div class="line"><span class="fn">{{ $frame['function'] ?: '(main)' }}</span><span class="loc">{{ $location }}</span>{!! $links !!}</div>
    </div>
@endif
