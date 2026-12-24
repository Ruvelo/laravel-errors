<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Tests\TestCase;

/** The transaction a test wraps itself in doesn't hold errors back. */
final class TestTransactionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_errors_are_written_inside_a_test_transaction(): void
    {
        report(new RuntimeException('Visible to the test'));
        Errors::flush();

        $this->assertSame('Visible to the test', $this->onlyIssue()->message);
    }
}
