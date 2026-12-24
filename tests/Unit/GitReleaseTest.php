<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ruvelo\Errors\Capture\GitRelease;

final class GitReleaseTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/ruvelo-errors-git-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/.git/refs/heads', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function test_a_branch(): void
    {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->root.'/.git/refs/heads/main', str_repeat('a1b2', 10)."\n");

        $this->assertSame('a1b2a1b2a1b2', GitRelease::read($this->root));
    }

    public function test_a_packed_ref(): void
    {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->root.'/.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n".str_repeat('c3d4', 10)." refs/heads/main\n");

        $this->assertSame('c3d4c3d4c3d4', GitRelease::read($this->root));
    }

    public function test_a_detached_head(): void
    {
        file_put_contents($this->root.'/.git/HEAD', str_repeat('e5f6', 10)."\n");

        $this->assertSame('e5f6e5f6e5f6', GitRelease::read($this->root));
    }

    public function test_no_git(): void
    {
        $this->assertNull(GitRelease::read($this->root.'/nowhere'));
    }
}
