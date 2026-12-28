<div class="wrap">
    <header class="top">
        <a class="brand" href="{{ route('errors.index') }}">{{ __('ruvelo-errors::dashboard.errors') }} <span>· {{ config('app.name') }}</span></a>
        <span class="muted">@if (config('errors.crons.enabled') && Route::has('errors.crons'))<a href="{{ route('errors.crons') }}">{{ __('ruvelo-errors::dashboard.crons') }}</a> · @endif{{ app()->environment() }}</span>
    </header>
    @if (session('ruvelo-errors.status'))
        <p class="notice" role="status">{{ session('ruvelo-errors.status') }}</p>
    @endif
    @yield('content')
</div>
