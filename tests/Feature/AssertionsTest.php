<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\TestCase;

final class AssertionsTest extends TestCase
{
    public function test_assert_recorded(): void
    {
        Errors::assertNothingRecorded();

        Route::get('/pay', fn () => throw new \RuntimeException('Card declined'));
        $this->get('/pay')->assertServerError();

        Errors::assertRecorded(\RuntimeException::class);
        Errors::assertRecorded(\RuntimeException::class, fn (Issue $issue): bool => $issue->message === 'Card declined');
        Errors::assertRecorded(fn (Issue $issue): bool => str_starts_with($issue->message, 'Card'));
        Errors::assertNotRecorded(\LogicException::class);
        Errors::assertNotRecorded(\RuntimeException::class, fn (Issue $issue): bool => $issue->message === 'Basket empty');
    }

    public function test_failures_say_what_was_recorded(): void
    {
        $this->reportNow(new \RuntimeException('Card declined'));

        try {
            Errors::assertRecorded(\LogicException::class);
            $this->fail('assertRecorded passed');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('No [LogicException] error was recorded. Recorded: RuntimeException (Card declined).', $e->getMessage());
        }

        $this->expectException(AssertionFailedError::class);
        Errors::assertNothingRecorded();
    }
}
