@php($nonce = rescue(fn () => \Illuminate\Support\Facades\Vite::cspNonce(), null, false))
<style @if ($nonce) nonce="{{ $nonce }}" @endif>
    .errors-feedback { max-width: 28rem; margin: 2rem auto; padding: 1.25rem; border: 1px solid rgba(127, 127, 127, .3); border-radius: calc(var(--ruvelo-radius, 8px) * 1.5); font: 15px/1.5 var(--ruvelo-font, system-ui, -apple-system, "Segoe UI", sans-serif); text-align: left; color: inherit; }
    .errors-feedback p { margin: 0 0 .75rem; }
    .errors-feedback label { display: block; margin: 0 0 .6rem; font-size: 14px; }
    .errors-feedback textarea, .errors-feedback input { display: block; width: 100%; box-sizing: border-box; margin-top: .25rem; padding: .45rem .6rem; font: inherit; border: 1px solid rgba(127, 127, 127, .4); border-radius: 8px; background: transparent; color: inherit; }
    .errors-feedback .errors-pair { display: flex; gap: .6rem; }
    .errors-feedback .errors-pair label { flex: 1; }
    .errors-feedback button { font: inherit; padding: .45rem 1.1rem; border-radius: var(--ruvelo-button-radius, var(--ruvelo-radius, 999px)); border: 0; background: var(--ruvelo-accent, #3d4eff); color: var(--ruvelo-on-accent, #fff); cursor: pointer; }
</style>
<form class="errors-feedback" method="post" action="{{ route('errors.feedback') }}" data-errors-feedback>
    <input type="hidden" name="token" value="{{ $token }}">
    <p><strong>{{ __('Tell us what happened') }}</strong><br>{{ __('We’ve been told about this error. What you were doing helps us fix it.') }}</p>
    <label>{{ __('What were you doing?') }}<textarea name="comments" rows="3" maxlength="2000" required></textarea></label>
    <div class="errors-pair">
        <label>{{ __('Name') }}<input name="name" maxlength="120" autocomplete="name"></label>
        <label>{{ __('Email') }}<input type="email" name="email" maxlength="190" autocomplete="email"></label>
    </div>
    <button type="submit">{{ __('Send') }}</button>
</form>
