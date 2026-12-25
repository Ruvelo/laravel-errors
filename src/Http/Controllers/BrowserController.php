<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\RateLimiter;
use Ruvelo\Errors\Capture\Recorder;

/**
 * Where a page's script sends its errors (errors.browser). Public, so it
 * takes little on trust: only its own site's pages, 16 KB at most, a few
 * a minute from one address, and never what's noise (extensions, bots,
 * other sites' scripts the browser won't describe).
 */
final class BrowserController extends Controller
{
    private const BYTES = 16384;

    /** Not the page's errors: what browsers and extensions say about themselves. */
    private const NOISE = [
        'Script error',
        'ResizeObserver loop',
        'chrome-extension://',
        'moz-extension://',
        'safari-extension://',
        'safari-web-extension://',
        'webkit-masked-url://',
    ];

    public function store(Request $request, Recorder $recorder): Response
    {
        $nothing = response()->noContent();

        if (! $this->sameSite($request) || strlen($request->getContent()) > self::BYTES) {
            return $nothing;
        }

        if (preg_match('/bot\b|crawler|spider|HeadlessChrome|Lighthouse/i', (string) $request->userAgent()) === 1) {
            return $nothing;
        }

        $limit = max(1, (int) config('errors.browser.per_minute', 10));

        if (! RateLimiter::attempt('ruvelo-errors:browser:'.sha1((string) $request->ip()), $limit, fn (): bool => true)) {
            return $nothing;
        }

        $data = json_decode($request->getContent(), true);

        if (! is_array($data)) {
            return $nothing;
        }

        $error = [
            'name' => $this->text($data['n'] ?? null, 64),
            'message' => $this->text($data['m'] ?? null, 4000),
            'stack' => $this->text($data['s'] ?? null, 8192),
            'page' => $this->text($data['u'] ?? null, 2000),
            'file' => $this->text($data['f'] ?? null, 2000) ?: null,
            'line' => is_int($data['l'] ?? null) ? $data['l'] : null,
        ];

        if ($error['message'] === '' && $error['stack'] === '') {
            return $nothing;
        }

        $ignore = [...self::NOISE, ...array_values(array_filter((array) config('errors.browser.ignore', []), fn ($value): bool => is_string($value) && $value !== ''))];

        foreach ($ignore as $noise) {
            if (str_contains($error['message'], $noise) || str_contains($error['stack'], $noise) || str_contains((string) $error['file'], $noise)) {
                return $nothing;
            }
        }

        $recorder->browser($error, $request);

        return $nothing;
    }

    /** Sent by one of the site's own pages: the Origin, or else the Referer, is this host. */
    private function sameSite(Request $request): bool
    {
        $from = $request->headers->get('Origin') ?: $request->headers->get('Referer');
        $host = is_string($from) ? parse_url($from, PHP_URL_HOST) : null;

        return is_string($host) && strcasecmp($host, $request->getHost()) === 0;
    }

    private function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr($value, 0, $max) : '';
    }
}
