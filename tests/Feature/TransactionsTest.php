<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\TestCase;

/** An error reported inside a database transaction is written once it ends. */
final class TransactionsTest extends TestCase
{
    public function test_an_error_reported_inside_a_transaction_that_rolls_back_is_kept(): void
    {
        DB::beginTransaction();
        DB::table('error_counts')->count();

        report(new RuntimeException('Stock went negative'));
        $this->assertSame(0, Issue::query()->count(), 'Nothing is written inside the transaction.');

        DB::rollBack();

        $this->assertSame('Stock went negative', $this->onlyIssue()->message);
    }

    public function test_an_error_waits_for_the_outermost_transaction(): void
    {
        DB::transaction(function (): void {
            DB::transaction(fn () => report(new RuntimeException('Inner')));

            $this->assertSame(0, Issue::query()->count());
        });

        $this->assertSame('Inner', $this->onlyIssue()->message);
    }

    public function test_an_error_caught_and_reported_inside_a_failing_transaction_survives(): void
    {
        try {
            DB::transaction(function (): void {
                try {
                    throw new RuntimeException('Payment provider timed out');
                } catch (RuntimeException $e) {
                    report($e);
                }

                throw new RuntimeException('Order not saved');
            });
        } catch (RuntimeException) {
            // The app handles it.
        }

        $this->assertSame('Payment provider timed out', $this->onlyIssue()->message);
    }

    public function test_a_transaction_on_another_connection_does_not_hold_errors_back(): void
    {
        config(['database.connections.other' => config('database.connections.testing')]);

        DB::connection('other')->beginTransaction();
        report(new RuntimeException('Elsewhere'));

        $this->assertSame('Elsewhere', $this->onlyIssue()->message);

        DB::connection('other')->rollBack();
    }
}
