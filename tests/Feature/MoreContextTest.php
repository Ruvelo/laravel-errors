<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class MoreContextTest extends TestCase
{
    public function test_log_messages_are_not_errors_by_default(): void
    {
        Log::error('Payment provider timed out');
        Errors::flush();

        $this->assertSame(0, Issue::query()->count());
    }

    public function test_a_job_source_says_where_and_which_attempt(): void
    {
        $recorder = $this->app->make(Recorder::class);

        $recorder->job('App\Jobs\SendInvoice', 'redis', 'emails', 2);
        $this->reportNow(Failures::refund());
        $recorder->job(null);

        $this->assertSame('job App\Jobs\SendInvoice (redis/emails, attempt 2)', Occurrence::query()->firstOrFail()->source);
    }

    public function test_the_request_body_is_left_out_by_default(): void
    {
        Route::post('/pay', fn () => throw Failures::refund());
        $this->post('/pay', ['amount' => 10])->assertStatus(500);

        $this->assertNull(Occurrence::query()->firstOrFail()->request['body'] ?? null);
    }

    public function test_the_request_body_can_be_kept_redacted(): void
    {
        config(['errors.request.body' => true]);
        Gate::define('viewErrors', fn ($user = null): bool => true);
        Route::post('/pay', fn () => throw Failures::refund());

        $this->post('/pay', ['amount' => 10, 'card_number' => '4242', 'password' => 'hunter2', 'receipt' => UploadedFile::fake()->create('scan.pdf')])->assertStatus(500);
        $this->postJson('/pay', ['amount' => 20] + array_fill_keys(range('a', 'h'), str_repeat('x', 900)))->assertStatus(500);

        [$form, $json] = Occurrence::query()->orderBy('id')->get()->all();
        $this->assertEquals(['amount' => 10, 'card_number' => '[redacted]', 'password' => '[redacted]', 'receipt' => '[file: scan.pdf]'], $form->request['body'] ?? null);
        $this->assertSame(['amount', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], $json->request['body']['keys'] ?? null);

        $this->get('/errors/'.$form->issue_id.'?occurrence='.$form->id)->assertSee('Request body')->assertSee('scan.pdf');
    }

    public function test_an_install_without_the_new_tables_still_records(): void
    {
        Schema::drop('error_tags');
        Schema::table('error_occurrences', fn ($table) => $table->dropColumn(['breadcrumbs', 'tags']));
        Schema::table('error_issues', fn ($table) => $table->dropColumn('users'));
        $this->schemaChanged();
        Gate::define('viewErrors', fn ($user = null): bool => true);

        Log::info('Before');
        $this->reportNow(Failures::refund());

        $issue = $this->onlyIssue();
        $this->assertSame(1, $issue->occurrences);
        $this->get('/errors')->assertOk()->assertSee('Card declined');
        $this->get('/errors/'.$issue->id)->assertOk()->assertDontSee('<h2>Breakdown</h2>', false);
    }

    public function test_a_broken_tags_table_never_costs_the_error_or_its_occurrence(): void
    {
        Schema::drop('error_tags');
        Schema::create('error_tags', fn ($table) => $table->string('nothing_like_it')->nullable());
        $this->schemaChanged();

        $this->reportNow(Failures::refund());

        $issue = $this->onlyIssue();
        $this->assertSame(1, $issue->occurrences);
        $this->assertSame(1, $issue->occurrenceRecords()->count());
    }
}
