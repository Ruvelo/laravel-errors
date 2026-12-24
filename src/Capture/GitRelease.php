<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

/**
 * The commit a git checkout is on, read from .git without running git.
 *
 * @internal
 */
final class GitRelease
{
    public static function read(string $root): ?string
    {
        $git = rtrim($root, '/').'/.git';

        // A worktree or submodule: .git is a file naming the real folder.
        if (is_file($git) && preg_match('/^gitdir:\s*(.+)$/m', (string) @file_get_contents($git), $m)) {
            $git = str_starts_with($m[1], '/') ? $m[1] : rtrim($root, '/').'/'.$m[1];
        }

        $head = @file_get_contents($git.'/HEAD');

        if (! is_string($head)) {
            return null;
        }

        $head = trim($head);

        if (preg_match('/^[0-9a-f]{40,64}$/', $head)) {
            return substr($head, 0, 12);
        }

        if (! preg_match('#^ref:\s*(refs/\S+)$#', $head, $m)) {
            return null;
        }

        $ref = @file_get_contents($git.'/'.$m[1]);

        if (is_string($ref) && preg_match('/^[0-9a-f]{40,64}/', trim($ref), $sha)) {
            return substr($sha[0], 0, 12);
        }

        $packed = @file_get_contents($git.'/packed-refs');

        if (is_string($packed) && preg_match('/^([0-9a-f]{40,64}) '.preg_quote($m[1], '/').'$/m', $packed, $sha)) {
            return substr($sha[1], 0, 12);
        }

        return null;
    }
}
