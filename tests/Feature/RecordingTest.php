<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Events\IssueCreated;
use Ruvelo\Errors\Events\IssueRegressed;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RecordingTest extends TestCase
{
    public function test_report_records_the_error_its_occurrence_and_its_day(): void
    {
        $this->reportNow(Failures::refund());

        $issue = $this->onlyIssue();

        $this->assertSame(RuntimeException::class, $issue->exception);
        $this->assertSame('Card declined', $issue->message);
        $this->assertSame('tests/Fixtures/Failures.php', $issue->file);
        $this->assertSame(Issue::OPEN, $issue->status);
        $this->assertSame(1, $issue->occurrences);
        $this->assertSame(1, array_sum($issue->daily()));

        $occurrence = $issue->occurrenceRecords()->firstOrFail();
        $this->assertSame('testing', $occurrence->environment);
        $this->assertSame(PHP_VERSION, $occurrence->php);
        $this->assertNotEmpty($occurrence->trace);
    }

    public function test_the_same_exception_reported_twice_counts_once(): void
    {
        $e = Failures::refund();

        report($e);
        report($e);
        Errors::record($e);
        Errors::flush();

        $this->assertSame(1, $this->onlyIssue()->occurrences);
    }

    public function test_ordinary_outcomes_are_not_errors(): void
    {
        config(['errors.ignore' => [\DomainException::class]]);

        foreach ([
            new HttpException(404),
            new HttpException(429),
            ValidationException::withMessages(['email' => 'Required']),
            new \DomainException('ignored by config'),
        ] as $e) {
            Errors::record($e);
        }

        Errors::flush();
        $this->assertSame(0, Issue::query()->count());

        // report() never passes HTTP exceptions on (Laravel's own rule);
        // recorded directly, a server error is an error.
        Errors::record(new HttpException(503, 'Down'));
        Errors::flush();
        $this->assertSame(1, Issue::query()->count());
    }

    public function test_dont_report_is_respected(): void
    {
        $this->app->make(ExceptionHandler::class)->dontReport(\UnexpectedValueException::class);

        $this->reportNow(new \UnexpectedValueException('nope'));

        $this->assertSame(0, Issue::query()->count());
    }

    public function test_a_web_request_writes_after_its_response_with_the_request(): void
    {
        Route::get('/checkout', function () {
            report(Failures::refund());

            return response((string) Issue::query()->count());
        })->name('checkout');

        $this->actingAs(new GenericUser(['id' => 7]))
            ->get('/checkout?step=2&token=abc', ['User-Agent' => 'Tests', 'X-Secret' => 'no', 'Cookie' => 'a=b'])
            ->assertOk()
            ->assertSee('0');

        $occurrence = $this->onlyIssue()->occurrenceRecords()->firstOrFail();

        $this->assertSame('GET', $occurrence->request['method'] ?? null);
        $this->assertSame('http://localhost/checkout?step=2&token=[redacted]', $occurrence->request['url'] ?? null);
        $this->assertSame('checkout', $occurrence->request['route'] ?? null);
        $this->assertSame('Tests', $occurrence->request['headers']['user-agent'] ?? null);
        $this->assertArrayNotHasKey('x-secret', $occurrence->request['headers'] ?? []);
        $this->assertArrayNotHasKey('cookie', $occurrence->request['headers'] ?? []);
        $this->assertArrayNotHasKey('ip', $occurrence->request ?? []);
        $this->assertSame('7', $occurrence->user_id);
        $this->assertSame('GET /checkout', $occurrence->source);
    }

    public function test_repeats_in_one_request_are_written_once_and_counted(): void
    {
        Route::get('/loop', function () {
            foreach (range(1, 5) as $i) {
                report(Failures::refund());
            }

            return 'ok';
        });

        $this->get('/loop')->assertOk();

        $issue = $this->onlyIssue();
        $this->assertSame(5, $issue->occurrences);
        $this->assertSame(1, Occurrence::query()->count());
        $this->assertSame(5, array_sum($issue->daily()));
    }

    public function test_an_uncaught_exception_is_recorded(): void
    {
        Route::get('/boom', fn () => throw Failures::refund());

        $this->get('/boom')->assertStatus(500);

        $this->assertSame('Card declined', $this->onlyIssue()->message);
    }

    public function test_the_command_running_is_the_source_also_after_it_finished(): void
    {
        $input = new ArrayInput([]);
        $output = new NullOutput;

        event(new CommandStarting('shop:sync', $input, $output));
        $this->reportNow(Failures::refund());

        // An uncaught exception is reported after Laravel says the command finished.
        event(new CommandFinished('shop:sync', $input, $output, 1));
        $this->reportNow(Failures::charge(1));

        $this->assertSame(['artisan shop:sync', 'artisan shop:sync'], Occurrence::query()->orderBy('id')->pluck('source')->all());
    }

    public function test_a_job_and_a_task_are_the_source(): void
    {
        $recorder = $this->app->make(Recorder::class);

        $recorder->job('App\Jobs\SendInvoice');
        $this->reportNow(Failures::refund());
        $recorder->job(null);

        $recorder->task('news:fetch');
        $this->reportNow(Failures::charge(1));
        $recorder->task(null);

        $this->assertSame(['job App\Jobs\SendInvoice', 'schedule news:fetch'], Occurrence::query()->orderBy('id')->pluck('source')->all());
    }

    public function test_context_and_release(): void
    {
        config(['errors.release' => 'v2.1.0']);
        Context::add('tenant', 'acme');
        Context::add('stripe_secret', 'sk_live_x');

        $this->reportNow(Failures::refund());

        $issue = $this->onlyIssue();
        $occurrence = $issue->occurrenceRecords()->firstOrFail();

        $this->assertSame(['tenant' => 'acme', 'stripe_secret' => '[redacted]'], $occurrence->context);
        $this->assertSame('v2.1.0', $occurrence->release);
        $this->assertSame('v2.1.0', $issue->last_release);
    }

    public function test_secrets_in_messages_are_redacted(): void
    {
        $this->reportNow(new RuntimeException('Could not reach https://api.test/?api_key=abc with Bearer abcdefghijklmnop'));

        $this->assertSame('Could not reach https://api.test/?api_key=[redacted] with Bearer [redacted]', $this->onlyIssue()->message);
    }

    public function test_only_the_latest_occurrences_are_kept(): void
    {
        config(['errors.occurrences_per_issue' => 3]);

        foreach (range(1, 5) as $i) {
            $this->reportNow(Failures::refund());
        }

        $this->assertSame(5, $this->onlyIssue()->occurrences);
        $this->assertSame(3, Occurrence::query()->count());
    }

    public function test_the_rate_limit_counts_what_it_drops(): void
    {
        config(['errors.rate_limit' => 3]);

        foreach (['a', 'b', 'c', 'd', 'e'] as $message) {
            $this->reportNow(new RuntimeException($message.' failed'));
        }

        $this->assertSame(3, Occurrence::query()->count());
        $this->assertSame(2, Errors::dropped());
    }

    public function test_a_resolved_error_that_comes_back_is_a_regression(): void
    {
        Event::fake([IssueCreated::class, IssueRegressed::class]);

        $this->reportNow(Failures::refund());
        Event::assertDispatched(IssueCreated::class);

        $issue = Errors::resolve($this->onlyIssue());
        $this->assertSame(Issue::RESOLVED, $issue->status);
        $this->assertNotNull($issue->resolved_at);

        $this->reportNow(Failures::refund());

        $issue->refresh();
        $this->assertSame(Issue::OPEN, $issue->status);
        $this->assertTrue($issue->isRegression());
        $this->assertNull($issue->resolved_at);
        $this->assertSame(2, $issue->occurrences);
        Event::assertDispatchedTimes(IssueRegressed::class, 1);

        $this->reportNow(Failures::refund());
        Event::assertDispatchedTimes(IssueRegressed::class, 1);
    }

    public function test_an_ignored_error_is_counted_and_stays_ignored(): void
    {
        $this->reportNow(Failures::refund());
        Errors::ignore($this->onlyIssue());

        $this->reportNow(Failures::refund());

        $issue = $this->onlyIssue();
        $this->assertSame(Issue::IGNORED, $issue->status);
        $this->assertSame(2, $issue->occurrences);
        $this->assertSame(2, (int) DB::table('error_counts')->where('issue_id', $issue->id)->sum('count'));
        // Counted, but its noise isn't kept.
        $this->assertSame(1, $issue->occurrenceRecords()->count());
    }

    public function test_recording_never_throws_and_says_why_in_the_log(): void
    {
        Log::spy();
        Schema::drop('error_feedback');
        Schema::drop('error_monitors');
        Schema::drop('error_aliases');
        Schema::drop('error_activity');
        Schema::drop('error_tags');
        Schema::drop('error_counts');
        Schema::drop('error_occurrences');
        Schema::drop('error_issues');
        $this->schemaChanged();

        $this->reportNow(Failures::refund());

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Ruvelo Errors could not record an error')->once();
    }

    public function test_recording_can_be_switched_off(): void
    {
        config(['errors.enabled' => false]);

        $this->reportNow(Failures::refund());

        $this->assertSame(0, Issue::query()->count());
    }

    public function test_the_feed_and_summaries(): void
    {
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(1));
        Errors::ignore(Issue::query()->where('message', 'like', 'Card declined for%')->firstOrFail());

        $feed = Errors::feed();

        $this->assertCount(2, $feed);
        $this->assertSame(['fingerprint', 'exception', 'message', 'where', 'occurrences', 'users', 'first_seen', 'last_seen', 'status', 'regressed', 'snoozed', 'assigned', 'url'], array_keys($feed[0]));
        $this->assertSame('RuntimeException', $feed[0]['exception']);
        $this->assertSame(1, Errors::countSince(now()->subDay()));
        $this->assertSame(2, Errors::recent(now()->subDay())[0]['occurrences']);
    }

    public function test_invalid_utf8_is_stored_cleaned_not_lost(): void
    {
        Context::add('upload', "name-\xC3\x28.csv");

        $this->reportNow(new RuntimeException("Could not parse \xB1\x31 row\x00 7"));

        $issue = $this->onlyIssue();
        $this->assertTrue(mb_check_encoding($issue->message, 'UTF-8'));
        $this->assertStringStartsWith('Could not parse', $issue->message);
        $this->assertStringContainsString('row 7', $issue->message);

        $context = $issue->occurrenceRecords()->firstOrFail()->context;
        $this->assertIsArray($context);
        $this->assertTrue(mb_check_encoding((string) $context['upload'], 'UTF-8'));
    }

    public function test_a_huge_message_and_context_are_bounded(): void
    {
        Context::add('rows', array_map(fn (int $i): string => str_repeat('x', 900).$i, range(1, 100)));

        $this->reportNow(new RuntimeException(str_repeat('Long message ', 100_000)));

        $issue = $this->onlyIssue();
        $this->assertLessThanOrEqual(2000, mb_strlen($issue->message));

        $context = $issue->occurrenceRecords()->firstOrFail()->context;
        $this->assertIsArray($context);
        $this->assertSame(['rows'], $context['keys']);
        $this->assertStringContainsString('Context left out', (string) $context['…']);
    }
}
