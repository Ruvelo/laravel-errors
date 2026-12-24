<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** The viewErrors gate: local only, unless the app defines it. */
final class Authorize
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Gate::allows('viewErrors'), 403);

        return $next($request);
    }
}
