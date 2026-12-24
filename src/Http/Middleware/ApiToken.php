<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * With errors.api.token set, the feed needs `Authorization: Bearer <token>`.
 * Without one, the app's own middleware must sign the caller in and the
 * viewErrors gate must let them through: the routes answer 404 unless
 * errors.api.middleware has more than the defaults, and 403 to a caller
 * the gate refuses.
 */
final class ApiToken
{
    private const DEFAULTS = ['api', 'throttle:30,1'];

    public function handle(Request $request, Closure $next): Response
    {
        $token = config('errors.api.token');

        if (is_string($token) && $token !== '') {
            abort_unless(is_string($given = $request->bearerToken()) && hash_equals($token, $given), 401);

            return $next($request);
        }

        $middleware = array_values(array_diff((array) config('errors.api.middleware', []), self::DEFAULTS));

        abort_if($middleware === [], 404);
        abort_unless(Gate::forUser($request->user())->allows('viewErrors'), 403);

        return $next($request);
    }
}
