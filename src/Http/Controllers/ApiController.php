<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Issue;

/**
 * The feed for a dashboard watching several apps, and the calls that let
 * it resolve, ignore and reopen.
 */
final class ApiController extends Controller
{
    public function index(Request $request, Errors $errors): JsonResponse
    {
        $status = $request->query('status');

        return response()->json([
            'generated_at' => Carbon::now()->toIso8601String(),
            'dropped' => $errors->dropped(),
            'errors' => $errors->feed(
                (int) $request->query('limit', 200),
                is_string($status) && in_array($status, Issue::STATUSES, true) ? $status : null,
            ),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function status(string $fingerprint, string $action, Errors $errors): JsonResponse
    {
        $issue = Issue::query()->where('fingerprint', $fingerprint)->first();

        abort_if($issue === null, 404);

        match ($action) {
            'resolve' => $errors->resolve($issue),
            'ignore' => $errors->ignore($issue),
            default => $errors->reopen($issue),
        };

        return response()->json([
            'fingerprint' => $issue->fingerprint,
            'status' => $issue->status,
        ]);
    }
}
