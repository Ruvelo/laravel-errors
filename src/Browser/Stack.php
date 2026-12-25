<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Browser;

use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\Capture\Text;

/**
 * A browser's error.stack, read into frames: Chrome's "at fn (url:1:2)",
 * Firefox's and Safari's "fn@url:1:2". A file of the page's own site is
 * its path; one of another site keeps its host. Frames of the site's own
 * scripts are the app's, but not node_modules or vendor bundles.
 *
 * @phpstan-import-type Frame from StackTrace
 *
 * @internal
 */
final class Stack
{
    private const FRAMES = 30;

    /**
     * @return list<Frame>
     */
    public static function frames(string $stack, string $host, ?string $file = null, ?int $line = null): array
    {
        $frames = [];

        foreach (preg_split('/\R/', mb_substr($stack, 0, 8192)) ?: [] as $text) {
            if (count($frames) >= self::FRAMES) {
                break;
            }

            if (preg_match('/^\s*at (?:(.+?) \()?(.+?):(\d+):(\d+)\)?\s*$/', $text, $match) === 1
                || preg_match('/^\s*([^@\s]*)@(.+?):(\d+):(\d+)\s*$/', $text, $match) === 1) {
                $frames[] = self::frame($match[2], (int) $match[3], $match[1], $host);
            }
        }

        if ($frames === [] && $file !== null && $file !== '') {
            $frames[] = self::frame($file, $line ?? 0, '', $host);
        }

        return $frames;
    }

    /** A bundle's file without the hash a build gives it: app-BxK3d9aF.js is app.js. */
    public static function stableFile(string $file): string
    {
        return (string) preg_replace('/[-.][A-Za-z0-9_]{8,}(?=\.m?js$)/', '', $file);
    }

    /**
     * @return Frame
     */
    private static function frame(string $url, int $line, string $function, string $host): array
    {
        $parts = parse_url($url);
        $own = is_array($parts) && isset($parts['host']) && strcasecmp($parts['host'], $host) === 0;
        $file = $own ? ($parts['path'] ?? '/') : (string) preg_replace('/[?#].*$/', '', $url);

        return [
            'file' => Text::clean($file, 500),
            'line' => max(0, $line),
            'function' => Text::clean($function === '' ? '{anonymous}' : $function, 200),
            'app' => $own && preg_match('~/(node_modules|vendor)/~', $file) !== 1,
        ];
    }
}
