<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\Log;
use Ruvelo\Errors\Exceptions\LoggedError;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class LoggedErrorsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('errors.logs', 'error');
    }

    public function test_log_messages_at_the_level_set_are_errors_grouped_by_wording(): void
    {
        Log::warning('Slow page');
        Log::error('Payment for order 1234 timed out');
        Log::critical('Payment for order 5678 timed out');
        Log::error('Stock sync failed');
        Log::error('Logged with its exception', ['exception' => Failures::refund()]);
        Errors::flush();

        $issues = Issue::query()->orderBy('id')->get();
        $this->assertSame([LoggedError::class], $issues->pluck('exception')->unique()->values()->all());
        // One error, showing its latest message.
        $this->assertSame(['Payment for order 5678 timed out', 'Stock sync failed'], $issues->pluck('message')->all());
        $this->assertSame(2, $issues->first()?->occurrences);
        // The trace leads to the line that logged it (in an app the package sits in vendor/, so that's its first app frame).
        $trace = $issues->first()?->occurrenceRecords()->firstOrFail()->trace ?? [];
        $this->assertContains('tests/Feature/LoggedErrorsTest.php', array_column($trace, 'file'));
    }
}
