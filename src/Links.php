<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;

/**
 * Where an error's page points: a frame in your editor or in the
 * repository, at the release it ran, and an issue for it in the tracker.
 * Each is off until errors.links says where.
 *
 * @internal
 */
final class Links
{
    /** Editors Laravel's own error page knows, by name. */
    private const EDITORS = [
        'phpstorm' => 'phpstorm://open?file={path}&line={line}',
        'idea' => 'idea://open?file={path}&line={line}',
        'vscode' => 'vscode://file/{path}:{line}',
        'vscode-insiders' => 'vscode-insiders://file/{path}:{line}',
        'vscodium' => 'vscodium://file/{path}:{line}',
        'cursor' => 'cursor://file/{path}:{line}',
        'windsurf' => 'windsurf://file/{path}:{line}',
        'zed' => 'zed://file/{path}:{line}',
        'sublime' => 'subl://open?url=file://{path}&line={line}',
        'textmate' => 'txmt://open?url=file://{path}&line={line}',
        'nova' => 'nova://open?path={path}&line={line}',
        'atom' => 'atom://core/open/file?filename={path}&line={line}',
        'emacs' => 'emacs://open?url=file://{path}&line={line}',
        'macvim' => 'mvim://open/?url=file://{path}&line={line}',
        'netbeans' => 'netbeans://open/?f={path}:{line}',
        'xdebug' => 'xdebug://{path}@{line}',
    ];

    /** A frame of the app in the editor, at its line. */
    public static function editor(string $file, ?int $line): ?string
    {
        $editor = config('errors.links.editor') ?: config('app.editor');

        if (! is_string($editor) || $editor === '' || $file === '') {
            return null;
        }

        $template = self::EDITORS[strtolower($editor)] ?? (str_contains($editor, '{path}') ? $editor : null);

        if ($template === null) {
            return null;
        }

        $root = config('errors.links.editor_path');
        $root = is_string($root) && $root !== '' ? $root : base_path();
        $path = str_starts_with($file, '/') ? $file : rtrim(str_replace('\\', '/', $root), '/').'/'.$file;

        return strtr($template, ['{path}' => self::encodePath($path), '{line}' => (string) ($line ?? 1)]);
    }

    /** A frame of the app in the repository, at the release it ran. */
    public static function source(string $file, ?int $line, ?string $release): ?string
    {
        if ($file === '' || str_starts_with($file, '/') || str_contains($file, '..')) {
            return null;
        }

        $template = config('errors.links.source');
        $template = is_string($template) && $template !== '' ? $template : self::sourceTemplate();

        if ($template === null) {
            return null;
        }

        $ref = is_string($release) && preg_match('/^[\w.\/-]{1,64}$/', $release) === 1 ? $release : 'HEAD';

        return strtr($template, [
            '{release}' => rawurlencode($ref),
            '{file}' => self::encodePath($file),
            '{line}' => (string) ($line ?? 1),
        ]);
    }

    /** A new issue in the repository's tracker, filled in with the error. */
    public static function newIssue(Issue $issue, ?Occurrence $occurrence): ?string
    {
        $repository = self::repository();

        if ($repository === null) {
            return null;
        }

        $title = mb_strimwidth($issue->shortException().': '.$issue->message, 0, 200, '…');
        // Browsers and trackers take URLs of about 8 KB.
        $body = mb_strimwidth(self::markdown($issue, $occurrence), 0, 5000, "\n…");

        return match ($repository['host']) {
            'github' => $repository['url'].'/issues/new?'.http_build_query(['title' => $title, 'body' => $body], '', '&', PHP_QUERY_RFC3986),
            'gitlab' => $repository['url'].'/-/issues/new?'.http_build_query(['issue' => ['title' => $title, 'description' => $body]], '', '&', PHP_QUERY_RFC3986),
            default => null,
        };
    }

    /** The error as Markdown, for an issue, a chat or a pull request. */
    public static function markdown(Issue $issue, ?Occurrence $occurrence): string
    {
        $lines = ['### '.$issue->shortException().': '.self::inline(mb_strimwidth($issue->message, 0, 200, '…')), ''];

        $facts = array_filter([
            $issue->location() !== '' ? '`'.$issue->location().'`' : null,
            number_format($issue->occurrences).' '.($issue->occurrences === 1 ? 'occurrence' : 'occurrences'),
            ($issue->users ?? 0) > 0 ? number_format($issue->users).' '.($issue->users === 1 ? 'person' : 'people') : null,
            $issue->first_seen_at ? 'first seen '.$issue->first_seen_at->toDateTimeString() : null,
            $issue->last_seen_at ? 'last seen '.$issue->last_seen_at->toDateTimeString() : null,
            $issue->last_release ? 'release `'.$issue->last_release.'`' : null,
        ]);
        $lines[] = implode(' · ', $facts);
        $lines[] = '';
        $lines[] = self::fenced($issue->message);

        if ($occurrence !== null) {
            $details = array_filter([
                'Exception' => $occurrence->exception !== $issue->exception ? $occurrence->exception : null,
                'Request' => isset($occurrence->request['method']) ? $occurrence->request['method'].' '.($occurrence->request['url'] ?? '') : null,
                'Route' => $occurrence->request['route'] ?? null,
                'Ran from' => $occurrence->source,
                'Environment' => $occurrence->environment,
                'Browser' => $occurrence->tags['browser'] ?? null,
                'System' => $occurrence->tags['os'] ?? null,
                'Versions' => 'PHP '.$occurrence->php.', Laravel '.$occurrence->laravel,
            ], fn ($value): bool => is_string($value) && $value !== '');

            foreach ($details as $label => $value) {
                $lines[] = '- **'.$label.':** `'.str_replace('`', "'", (string) $value).'`';
            }

            foreach ($occurrence->previous ?? [] as $cause) {
                $lines[] = '- **Caused by:** `'.$cause['exception'].'` '.self::inline(mb_strimwidth($cause['message'], 0, 200, '…')).($cause['where'] !== '' ? ' at `'.$cause['where'].'`' : '');
            }

            $frames = array_slice(array_values(array_filter($occurrence->trace, fn (array $frame): bool => $frame['app'])), 0, 10);

            if ($frames !== []) {
                $lines[] = '';
                $lines[] = self::fenced(implode("\n", array_map(
                    fn (array $frame): string => $frame['file'].($frame['line'] ? ':'.$frame['line'] : '').'  '.$frame['function'],
                    $frames,
                )));
            }

            $crumbs = array_slice($occurrence->breadcrumbs ?? [], -10);

            if ($crumbs !== []) {
                $lines[] = '';
                $lines[] = '**Before it:**';
                $lines[] = self::fenced(implode("\n", array_map(
                    fn (array $crumb): string => str_pad(number_format((float) ($crumb['t'] ?? 0), 1).' ms', 12, ' ', STR_PAD_LEFT).'  '.str_pad((string) ($crumb['category'] ?? ''), 6).'  '.mb_strimwidth((string) ($crumb['message'] ?? ''), 0, 160, '…'),
                    $crumbs,
                )));
            }
        }

        $url = Errors::url($issue);

        if ($url !== null) {
            $lines[] = '';
            $lines[] = '[See the error]('.$url.')';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array{host: string, url: string}|null
     */
    private static function repository(): ?array
    {
        $url = config('errors.links.repository');

        if (! is_string($url) || preg_match('~^https://[^/\s]+/[^\s?#]+$~', $url = rtrim(trim($url), '/')) !== 1) {
            return null;
        }

        $url = (string) preg_replace('/\.git$/', '', $url);
        $host = (string) parse_url($url, PHP_URL_HOST);

        return [
            'host' => match (true) {
                $host === 'github.com' || str_starts_with($host, 'github.') => 'github',
                $host === 'bitbucket.org' => 'bitbucket',
                default => 'gitlab',
            },
            'url' => $url,
        ];
    }

    private static function sourceTemplate(): ?string
    {
        $repository = self::repository();

        return match ($repository['host'] ?? null) {
            null => null,
            'github' => $repository['url'].'/blob/{release}/{file}#L{line}',
            'bitbucket' => $repository['url'].'/src/{release}/{file}#lines-{line}',
            default => $repository['url'].'/-/blob/{release}/{file}#L{line}',
        };
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /** A code block that the text can't close. */
    private static function fenced(string $text): string
    {
        preg_match_all('/`+/', $text, $runs);
        $fence = str_repeat('`', max(3, 1 + max([0, ...array_map(strlen(...), $runs[0])])));

        return $fence."\n".$text."\n".$fence;
    }

    private static function inline(string $text): string
    {
        return (string) preg_replace('/[\\\\`*_\[\]<>|~#]/', '\\\\$0', str_replace("\n", ' ', $text));
    }
}
