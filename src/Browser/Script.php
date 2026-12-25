<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Browser;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Throwable;

/**
 * The script @errorsBrowser puts in a page: about 1 KB, inline, sending
 * each uncaught error and unhandled rejection to the app as it happens,
 * ten a page at most. Nothing when errors.browser is off.
 *
 * @internal
 */
final class Script
{
    public static function render(): string
    {
        if (! config('errors.browser.enabled', false) || ! Route::has('errors.browser')) {
            return '';
        }

        $sample = min(1.0, max(0.0, (float) config('errors.browser.sample', 1.0)));
        $settings = json_encode(['u' => route('errors.browser', [], false), 's' => $sample], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        try {
            $nonce = class_exists(Vite::class) ? Vite::cspNonce() : null;
        } catch (Throwable) {
            $nonce = null;
        }

        $attribute = is_string($nonce) && $nonce !== '' ? ' nonce="'.e($nonce).'"' : '';

        return '<script'.$attribute.'>'.str_replace('SETTINGS', (string) $settings, self::JS).'</script>';
    }

    private const JS = <<<'JS'
(function(c,n){function send(name,message,stack,file,line){if(n++>9||Math.random()>=c.s)return;try{var b=JSON.stringify({n:String(name||'Error'),m:String(message||''),s:String(stack||''),u:location.href,f:file||'',l:line||0});if(!(navigator.sendBeacon&&navigator.sendBeacon(c.u,new Blob([b],{type:'application/json'}))))fetch(c.u,{method:'POST',body:b,keepalive:true,credentials:'same-origin',headers:{'Content-Type':'application/json'}})}catch(x){}}addEventListener('error',function(e){var r=e.error;if(!e.message&&!r)return;send(r&&r.name,e.message||(r&&r.message),r&&r.stack,e.filename,e.lineno)});addEventListener('unhandledrejection',function(e){var r=e.reason,m;if(r&&r.stack&&r.message!==undefined)return send(r.name,r.message,r.stack);try{m=typeof r==='string'?r:JSON.stringify(r)}catch(x){m=String(r)}send('UnhandledRejection',m,'')})})(SETTINGS,0);
JS;
}
