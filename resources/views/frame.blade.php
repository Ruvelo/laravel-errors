@php($location = $frame['file'].($frame['line'] ? ':'.$frame['line'] : ''))
@if (isset($frame['code']))
    <details class="frame app" @if ($open) open @endif>
        <summary><span class="fn">{{ $frame['function'] ?: '(main)' }}</span><span class="loc">{{ $location }}</span></summary>
        <pre class="code">@foreach ($frame['code'] as $number => $text)<span @class(['hit' => (int) $number === (int) $frame['line']])><b>{{ $number }}</b>{{ $text }}</span>@endforeach</pre>
    </details>
@else
    <div @class(['frame', 'app' => $frame['app'], 'vendor' => ! $frame['app']])>
        <div class="line"><span class="fn">{{ $frame['function'] ?: '(main)' }}</span><span class="loc">{{ $location }}</span></div>
    </div>
@endif
