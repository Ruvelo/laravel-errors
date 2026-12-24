<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Ruvelo\Errors\Capture\Breadcrumbs;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Links;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class BreadcrumbsTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private function crumbs(): array
    {
        return Occurrence::query()->latest('id')->firstOrFail()->breadcrumbs ?? [];
    }

    public function test_what_happened_before_the_error_is_kept_with_it(): void
    {
        Http::fake(['api.test/*' => Http::response('', 502)]);

        Route::get('/orders/{order}', function () {
            DB::select('select ? as total', [99]);
            Log::info('Charging the card');
            Http::get('https://api.test/charge?api_key=abc');

            throw Failures::refund();
        })->name('orders.show');

        $this->get('/orders/5')->assertStatus(500);

        $crumbs = $this->crumbs();
        $this->assertSame(['route', 'query', 'log', 'http'], array_column($crumbs, 'category'));
        $this->assertSame('GET /orders/{order}', $crumbs[0]['message']);
        $this->assertSame(['name' => 'orders.show'], $crumbs[0]['data']);

        // The SQL, never its bindings.
        $this->assertSame('select ? as total', $crumbs[1]['message']);
        $this->assertSame(['ms'], array_keys($crumbs[1]['data']));

        $this->assertSame('Charging the card', $crumbs[2]['message']);
        $this->assertSame('GET https://api.test/charge?api_key=[redacted]', $crumbs[3]['message']);
        $this->assertSame(['status' => 502], $crumbs[3]['data']);
        $this->assertSame('warning', $crumbs[3]['level']);

        foreach ($crumbs as $crumb) {
            $this->assertLessThanOrEqual(0, $crumb['t']);
        }
    }

    public function test_the_package_own_queries_are_left_out(): void
    {
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(1));

        foreach ($this->crumbs() as $crumb) {
            $this->assertStringNotContainsString('error_', $crumb['message']);
        }
    }

    public function test_each_job_starts_afresh(): void
    {
        Log::info('From the job before');
        event(new JobProcessing('redis', $this->createConfiguredStub(Job::class, ['resolveName' => 'App\Jobs\SendInvoice', 'getQueue' => 'emails', 'attempts' => 2])));
        Log::info('From this job');

        $this->reportNow(Failures::refund());

        $crumbs = $this->crumbs();
        $this->assertSame(['Processing App\Jobs\SendInvoice', 'From this job'], array_column($crumbs, 'message'));
        $this->assertEquals(['queue' => 'emails', 'attempt' => 2], $crumbs[0]['data']);

        event(new JobProcessing('sync', $this->createConfiguredStub(Job::class, ['resolveName' => 'App\Jobs\Notify'])));
        $this->reportNow(Failures::charge(1));

        $this->assertSame(['Processing App\Jobs\SendInvoice', 'From this job', 'Card declined', 'Processing App\Jobs\Notify'], array_column($this->crumbs(), 'message'));
    }

    public function test_only_the_latest_are_kept_and_secrets_are_masked(): void
    {
        config(['errors.breadcrumbs.max' => 3]);
        $crumbs = $this->app->make(Breadcrumbs::class);
        $crumbs->reset(); // As each request, job and command starts.

        foreach (range(1, 5) as $i) {
            $crumbs->add('step', "Step {$i}");
        }
        $crumbs->add('auth', 'Signed in with Bearer abcdefghijklmnop', ['password' => 'hunter2', 'user' => 7, 'nested' => ['no']]);

        $this->reportNow(Failures::refund());

        $kept = $this->crumbs();
        $this->assertSame(['Step 4', 'Step 5', 'Signed in with Bearer [redacted]'], array_column($kept, 'message'));
        $this->assertEquals(['password' => '[redacted]', 'user' => 7], $kept[2]['data']);
    }

    public function test_they_can_be_switched_off(): void
    {
        config(['errors.breadcrumbs.enabled' => false]);
        $this->app->make(Breadcrumbs::class)->add('step', 'Hidden');

        $this->reportNow(Failures::refund());

        $this->assertNull(Occurrence::query()->firstOrFail()->breadcrumbs);
    }

    public function test_the_page_shows_them(): void
    {
        Gate::define('viewErrors', fn ($user = null): bool => true);
        $this->app->make(Breadcrumbs::class)->add('log', 'Charging the card');
        $this->reportNow(Failures::refund());

        $this->get('/errors/'.$this->onlyIssue()->id)
            ->assertOk()
            ->assertSee('Breadcrumbs')
            ->assertSee('Charging the card');
    }

    public function test_the_markdown_copy_has_the_last_of_them(): void
    {
        Errors::breadcrumb('payment', 'Charging the card');
        $this->reportNow(Failures::refund());

        $issue = $this->onlyIssue();
        $markdown = Links::markdown($issue, $issue->occurrenceRecords()->firstOrFail());

        $this->assertStringContainsString('**Before it:**', $markdown);
        $this->assertStringContainsString('Charging the card', $markdown);
    }

    public function test_a_breadcrumb_that_fails_never_breaks_the_app(): void
    {
        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willThrowException(new \RuntimeException('Broken payload'));

        event(new JobProcessing('redis', $job));
        Log::info('Still running');
        $this->reportNow(Failures::refund());

        $this->assertSame(['Still running'], array_column($this->crumbs(), 'message'));
    }

    public function test_a_crumb_is_cut_when_added_and_cleaned_when_kept(): void
    {
        $crumbs = $this->app->make(Breadcrumbs::class);
        $crumbs->reset();
        $crumbs->add('log', "Bad \xC3 bytes \x07 and ".str_repeat('x', 100_000));

        $this->reportNow(Failures::refund());

        $message = $this->crumbs()[0]['message'];
        $this->assertTrue(mb_check_encoding($message, 'UTF-8'));
        $this->assertStringStartsWith('Bad', $message);
        $this->assertStringNotContainsString("\x07", $message);
        $this->assertLessThanOrEqual(500, mb_strlen($message));
    }
}
