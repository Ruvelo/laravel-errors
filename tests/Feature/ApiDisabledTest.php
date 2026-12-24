<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Ruvelo\Errors\Tests\TestCase;

final class ApiDisabledTest extends TestCase
{
    public function test_the_feed_is_off_by_default(): void
    {
        $this->getJson('/api/errors', ['Authorization' => 'Bearer anything'])->assertNotFound();
    }
}
