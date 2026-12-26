<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $saved ? __('Thank you') : __('Not sent') }} · {{ config('app.name') }}</title>
    <style @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        body { font: 16px/1.6 system-ui, -apple-system, 'Segoe UI', sans-serif; max-width: 32rem; margin: 15vh auto; padding: 0 1.5rem; text-align: center; }
        h1 { font-size: 1.4rem; }
    </style>
</head>
<body>
    @if ($saved)
        <h1>{{ __('Thank you') }}</h1>
        <p>{{ __('We’ve got it, with the error you saw.') }}</p>
    @else
        <h1>{{ __('Not sent') }}</h1>
        <p>{{ __('The form was empty, had expired, or was already sent.') }}</p>
    @endif
    <p><a href="{{ url('/') }}">{{ __('Back to the site') }}</a></p>
</body>
</html>
