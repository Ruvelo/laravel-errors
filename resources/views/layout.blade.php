{{--
    Every page extends this. Without a layout of yours (ERRORS_LAYOUT or
    RUVELO_LAYOUT) the pages stand on their own; with one, they sit inside
    that layout's `section`, under your header, in your colours.
--}}
@if ($errorsLayout = config('errors.layout.view'))
    @if ($errorsHead = config('errors.layout.head_section'))
        @section($errorsHead)
            {!! View::yieldContent($errorsHead) !!}
            @include('ruvelo-errors::partials.styles', ['embedded' => true])
        @overwrite
    @endif
    {{-- The page's own `content` is printed in this frame first, so your section may be called `content` too. --}}
    @section(config('errors.layout.section', 'content'))
        <div class="ruvelo-errors ruvelo-errors--embedded">
            @unless ($errorsHead)
                @include('ruvelo-errors::partials.styles', ['embedded' => true])
            @endunless
            @include('ruvelo-errors::partials.chrome')
        </div>
    @overwrite
@endif
@extends($errorsLayout ?: 'ruvelo-errors::standalone')
