<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PDOException;
use RuntimeException;
use Ruvelo\Errors\Capture\Fingerprint;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Tests\TestCase;

/** What an error carries that mustn't be stored, and errors that must still be. */
final class CaptureSafetyTest extends TestCase
{
    public function test_a_query_error_keeps_its_sql_but_not_the_values_bound_to_it(): void
    {
        $this->reportNow(new QueryException(
            'mysql',
            'insert into `users` (`email`, `password`) values (?, ?)',
            ['maya@halyard.test', '$2y$12$SECRETHASHSECRETHASH'],
            new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'maya@halyard.test' for key 'users.users_email_unique'"),
        ));

        $issue = $this->onlyIssue();
        // What's stored, less the source lines shown with each frame (this test spells the values out).
        $stored = $issue->message.json_encode(Occurrence::query()->get(['message', 'request', 'context']));

        $this->assertStringNotContainsString('maya@halyard.test', $stored);
        $this->assertStringNotContainsString('SECRETHASH', $stored);
        $this->assertStringContainsString("Duplicate entry '[redacted]' for key", $issue->message);
        $this->assertStringContainsString('(SQL: insert into `users` (`email`, `password`) values (?, ?))', $issue->message);
    }

    public function test_a_real_query_error_doesnt_store_its_bindings(): void
    {
        try {
            DB::select('select * from missing_table where token = ?', ['tok_live_SECRET123']);
        } catch (QueryException $e) {
            $this->reportNow($e);
        }

        $this->assertStringNotContainsString('tok_live_SECRET123', $this->onlyIssue()->message);
        $this->assertStringContainsString('where token = ?', $this->onlyIssue()->message);
    }

    public function test_postgresql_repeats_values_in_its_messages_too(): void
    {
        $e = new QueryException('pgsql', 'insert into "users" ("email") values (?)', ['maya@halyard.test'], new PDOException(
            "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (email)=(maya@halyard.test) already exists."
        ));

        $this->assertStringNotContainsString('maya@halyard.test', Fingerprint::message($e));
        $this->assertStringContainsString('Key (email)=([redacted]) already exists', Fingerprint::message($e));
    }

    public function test_query_errors_with_different_values_are_one_error(): void
    {
        $query = fn (string $email) => new QueryException('mysql', 'select * from `users` where `email` = ?', [$email], new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));

        $this->assertSame(
            Fingerprint::normalise(Fingerprint::message($query('maya@halyard.test'))),
            Fingerprint::normalise(Fingerprint::message($query('tom@halyard.test'))),
        );
    }

    public function test_tokens_in_the_path_are_blanked(): void
    {
        Route::get('/reset-password/{token}', fn () => throw new RuntimeException('Reset failed'))->middleware('web');

        $this->get('/reset-password/f4c9e1b27aa0secret?email=maya%40halyard.test');

        $url = (string) ($this->onlyIssue()->occurrenceRecords()->firstOrFail()->request['url'] ?? '');

        $this->assertStringNotContainsString('f4c9e1b27aa0secret', $url);
        $this->assertSame('http://localhost/reset-password/[redacted]?email=maya%40halyard.test', $url);
    }

    public function test_an_anonymous_exception_class_is_stored(): void
    {
        $this->reportNow(new class('Anonymous failure') extends RuntimeException {});

        $issue = $this->onlyIssue();

        $this->assertSame('RuntimeException@anonymous', $issue->exception);
        $this->assertStringNotContainsString("\0", $issue->exception);
    }

    public function test_a_huge_message_is_recorded_quickly(): void
    {
        $started = microtime(true);
        $this->reportNow(new RuntimeException('Upstream said: '.str_repeat("<html>\xB1 body </html>", 400_000)));

        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertLessThanOrEqual(2000, mb_strlen($this->onlyIssue()->message));
    }

    public function test_closures_in_route_files_are_named_relative_to_the_app(): void
    {
        $closure = require __DIR__.'/../Fixtures/routes.php';
        $this->reportNow($closure());

        $frames = $this->onlyIssue()->occurrenceRecords()->firstOrFail()->trace;

        $this->assertStringNotContainsString((string) realpath(self::ROOT), (string) json_encode($frames));

        if (PHP_VERSION_ID >= 80400) {
            $this->assertStringEndsWith('{closure:tests/Fixtures/routes.php:6}', (string) ($frames[0]['function'] ?? ''));
        }
    }

    public function test_a_middleware_that_passes_the_request_on_is_not_where_the_error_is(): void
    {
        $frames = [
            ['file' => 'vendor/livewire/livewire/src/Upload.php', 'line' => 40, 'function' => 'Livewire\Upload->store', 'app' => false],
            ['file' => 'vendor/laravel/framework/src/Illuminate/Pipeline/Pipeline.php', 'line' => 180, 'function' => 'Illuminate\Pipeline\Pipeline->{closure:Illuminate\Pipeline\Pipeline::prepareDestination():178}', 'app' => false],
            ['file' => 'app/Http/Middleware/SetLocale.php', 'line' => 22, 'function' => 'App\Http\Middleware\SetLocale->handle', 'app' => true],
            ['file' => 'vendor/laravel/framework/src/Illuminate/Pipeline/Pipeline.php', 'line' => 219, 'function' => 'Illuminate\Pipeline\Pipeline->{closure:{closure:Illuminate\Pipeline\Pipeline::carry():194}:195}', 'app' => false],
        ];

        $this->assertNull(StackTrace::appFrame($frames));

        // A middleware's own code is still the place.
        $frames[0] = ['file' => 'app/Http/Middleware/SetLocale.php', 'line' => 18, 'function' => 'App\Http\Middleware\SetLocale->handle', 'app' => true];
        $this->assertSame(18, StackTrace::appFrame($frames)['line'] ?? null);
    }

    public function test_after_a_failed_task_the_next_errors_are_not_its(): void
    {
        $recorder = $this->app->make(Recorder::class);
        $recorder->task('payouts:reconcile');
        $recorder->sourceFailed();

        $this->reportNow(new RuntimeException('The task failed'));
        $this->reportNow(new RuntimeException('Something else, later'));

        $sources = Occurrence::query()->orderBy('id')->pluck('source')->all();
        $this->assertSame('schedule payouts:reconcile', $sources[0]);
        $this->assertNotSame('schedule payouts:reconcile', $sources[1] ?? null);
    }

    public function test_a_web_request_is_the_source_whatever_ran_before(): void
    {
        $this->app->make(Recorder::class)->task('payouts:reconcile');
        Route::get('/checkout', fn () => throw new RuntimeException('Checkout failed'));

        $this->get('/checkout');

        $this->assertSame('GET /checkout', $this->onlyIssue()->occurrenceRecords()->firstOrFail()->source);
    }

    public function test_each_octane_style_request_writes_when_it_terminates(): void
    {
        $base = $this->app;

        try {
            foreach (['/first', '/second'] as $path) {
                $sandbox = clone $base;
                Container::setInstance($sandbox);
                $sandbox->instance('request', Request::create($path));

                $base->make(Recorder::class)->capture(new RuntimeException('In '.$path));
                $sandbox->terminate();
            }
        } finally {
            Container::setInstance($base);
        }

        $this->assertSame(['GET /first', 'GET /second'], Occurrence::query()->orderBy('id')->pluck('source')->all());
    }

    public function test_a_failure_while_recording_is_logged(): void
    {
        Log::spy();
        Errors::fingerprintUsing(fn () => throw new RuntimeException('A broken callback'));

        try {
            $this->reportNow(new RuntimeException('Boom'));
        } finally {
            Errors::fingerprintUsing(null);
        }

        $this->assertSame(0, Issue::query()->count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Ruvelo Errors could not record an error' && str_contains($context['reason'], 'A broken callback'))->once();
    }

    public function test_the_chain_of_causes_is_kept_without_the_drivers_values(): void
    {
        $driver = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'maya@halyard.test' for key 'users_email_unique'");
        $query = new QueryException('mysql', 'insert into users (email) values (?)', ['maya@halyard.test'], $driver);
        $outer = new RuntimeException('Could not sign Maya up', 0, new \LogicException('Signup failed', 0, $query));

        $this->reportNow($outer);

        $previous = Occurrence::query()->firstOrFail()->previous;

        $this->assertIsArray($previous);
        $this->assertCount(2, $previous);
        $this->assertSame(\LogicException::class, $previous[0]['exception']);
        $this->assertSame('Signup failed', $previous[0]['message']);
        $this->assertStringContainsString('tests/Feature/CaptureSafetyTest.php:', $previous[0]['where']);
        $this->assertSame(QueryException::class, $previous[1]['exception']);
        $this->assertStringContainsString('(SQL: insert into users (email) values (?))', $previous[1]['message']);
        $this->assertStringNotContainsString('maya@halyard.test', (string) json_encode($previous));

        Gate::define('viewErrors', fn ($user = null): bool => true);
        $this->get('/errors/'.Issue::query()->firstOrFail()->id)->assertSee('Caused by')->assertSee('Signup failed');
    }

    public function test_an_error_with_no_cause_has_none(): void
    {
        $this->reportNow(new RuntimeException('alone'));

        $this->assertNull(Occurrence::query()->firstOrFail()->previous);
    }

    public function test_an_app_that_has_not_migrated_yet_still_records(): void
    {
        Schema::table('error_occurrences', fn ($table) => $table->dropColumn('previous'));
        $this->schemaChanged();

        $this->reportNow(new RuntimeException('Before the migration', 0, new \LogicException('cause')));

        $this->assertSame(1, Occurrence::query()->count());
    }
}
