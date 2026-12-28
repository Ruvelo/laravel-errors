<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\ViewException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The viewErrors gate: local only, unless the app defines it. The pages
 * show traces and requests, so they're never framed, cached or sniffed.
 *
 * Inside your layout (errors.layout.view), a page your layout fails to
 * render is shown again on its own: the error list must still open when
 * the error is in your layout. The failure is reported like any other.
 */
final class Authorize
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Gate::allows('viewErrors'), 403);

        $response = $next($request);

        if ($request->isMethod('GET') && config('errors.layout.view')
            && ($response->exception ?? null) instanceof ViewException) {
            config(['errors.layout.view' => null]);
            $response = $next($request);
        }

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
