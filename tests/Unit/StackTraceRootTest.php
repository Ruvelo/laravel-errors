<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ruvelo\Errors\Capture\StackTrace;

final class StackTraceRootTest extends TestCase
{
    public function test_a_symlinked_app_root_still_finds_the_apps_frames(): void
    {
        $link = sys_get_temp_dir().'/ruvelo-errors-root-'.bin2hex(random_bytes(4));
        $root = (string) realpath(__DIR__.'/../..');
        symlink($root, $link);

        try {
            $frame = (new StackTrace($link))->firstAppFrame(new RuntimeException('Here'));

            $this->assertNotNull($frame);
            $this->assertSame('tests/Unit/StackTraceRootTest.php', $frame['file']);
        } finally {
            unlink($link);
        }
    }
}
