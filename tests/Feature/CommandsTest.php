<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ruvelo\Errors\Exceptions\TestException;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class CommandsTest extends TestCase
{
    protected function tearDown(): void
    {
        // The import tests' own tables, which the migrations don't know about.
        if (isset($this->app)) {
            Schema::dropIfExists('error_events');
            Schema::dropIfExists('old_errors');
        }

        parent::tearDown();
    }

    public function test_list(): void
    {
        $this->reportNow(Failures::refund());

        $this->artisan('errors:list')->expectsOutputToContain('RuntimeException: Card declined')->assertSuccessful();
        $this->artisan('errors:list --status=resolved')->expectsOutputToContain('No errors.')->assertSuccessful();
        $this->artisan('errors:list --status=nope')->assertFailed();
    }

    public function test_show(): void
    {
        $this->reportNow(Failures::refund());
        $issue = Issue::query()->firstOrFail();

        $this->artisan('errors:show', ['issue' => $issue->id])
            ->expectsOutputToContain('Card declined')
            ->expectsOutputToContain('tests/Fixtures/Failures.php')
            ->assertSuccessful();

        $this->artisan('errors:show', ['issue' => $issue->fingerprint])->assertSuccessful();
        $this->artisan('errors:show', ['issue' => $issue->id, '--json' => true])->expectsOutputToContain('"fingerprint": "'.$issue->fingerprint.'"')->assertSuccessful();
        $this->artisan('errors:show', ['issue' => '999'])->expectsOutputToContain('No error [999]')->assertFailed();
    }

    public function test_resolve_ignore_and_reopen(): void
    {
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(1));
        [$a, $b] = Issue::query()->orderBy('id')->get()->all();

        $this->artisan('errors:resolve', ['issues' => [$a->id, $b->fingerprint]])->assertSuccessful();
        $this->assertSame([Issue::RESOLVED, Issue::RESOLVED], Issue::query()->orderBy('id')->pluck('status')->all());

        $this->artisan('errors:ignore', ['issues' => [$a->id]])->assertSuccessful();
        $this->assertSame(Issue::IGNORED, $a->refresh()->status);

        $this->artisan('errors:reopen', ['issues' => [$a->id, 'missing']])->assertFailed();
        $this->assertSame(Issue::OPEN, $a->refresh()->status);
    }

    public function test_prune(): void
    {
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(1));
        $this->reportNow(new \LogicException('Old and fixed'));

        Occurrence::query()->whereKey(1)->update(['created_at' => now()->subDays(40)]);
        Issue::query()->where('exception', \LogicException::class)->update(['status' => Issue::RESOLVED, 'last_seen_at' => now()->subDays(100)]);
        Issue::query()->where('message', 'like', 'Card declined for%')->update(['last_seen_at' => now()->subDays(100)]); // open: kept

        $this->artisan('errors:prune')->expectsOutputToContain('Pruned 1 occurrences, 1 errors')->assertSuccessful();

        $this->assertSame(2, Issue::query()->count());
        $this->assertSame(0, Issue::query()->where('exception', \LogicException::class)->count());
        $this->assertSame(1, Occurrence::query()->count());
    }

    public function test_what_was_stored_is_never_read_as_console_tags(): void
    {
        $this->reportNow(new \RuntimeException('Expected <error>, got </> and <href=https://evil.test>link</>'));

        $this->artisan('errors:show', ['issue' => Issue::query()->firstOrFail()->id])
            ->expectsOutputToContain('Expected <error>, got </> and <href=https://evil.test>link</>')
            ->assertSuccessful();
        $this->artisan('errors:list')->expectsOutputToContain('Expected <error>')->assertSuccessful();
        $this->artisan('errors:list --json')->expectsOutputToContain('Expected <error>, got </>')->assertSuccessful();
    }

    public function test_doctor(): void
    {
        config(['errors.notifications.mail' => ['ops@shop.test'], 'mail.default' => 'log', 'errors.release' => 'v2.1']);

        $this->artisan('errors:doctor')
            ->expectsOutputToContain('Recording')
            ->expectsOutputToContain('the mailer is log')
            ->expectsOutputToContain('v2.1 (ERRORS_RELEASE)')
            ->expectsOutputToContain('nobody can see them here')
            ->expectsOutputToContain('Errors are recorded')
            ->assertSuccessful();
    }

    public function test_doctor_fails_without_the_tables(): void
    {
        Schema::drop('error_counts');

        $this->artisan('errors:doctor')->expectsOutputToContain('no error_counts table')->expectsOutputToContain('1 thing to fix')->assertFailed();
    }

    public function test_doctor_fails_when_recording_is_off(): void
    {
        config(['errors.enabled' => false]);

        $this->artisan('errors:doctor')->expectsOutputToContain('ERRORS_ENABLED=false')->assertFailed();
    }

    public function test_prune_can_be_left_to_the_app(): void
    {
        config(['errors.prune.schedule' => false]);

        $events = collect($this->app->make(Schedule::class)->events());

        $this->assertNull($events->first(fn ($event): bool => str_contains((string) $event->command, 'errors:prune')));
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $events = collect($this->app->make(Schedule::class)->events());

        $prune = $events->first(fn ($event): bool => str_contains((string) $event->command, 'errors:prune'));

        $this->assertNotNull($prune);
        $this->assertSame('0 0 * * *', $prune->expression);
    }

    public function test_test_records_a_test_error(): void
    {
        $this->artisan('errors:test')->expectsOutputToContain('Recorded')->assertSuccessful();
        $this->artisan('errors:test')->assertSuccessful();

        $issue = Issue::query()->where('exception', TestException::class)->firstOrFail();
        $this->assertSame(2, $issue->occurrences);
    }

    public function test_test_says_what_is_wrong(): void
    {
        config(['errors.ignore' => [TestException::class]]);

        $this->artisan('errors:test')->expectsOutputToContain('was not recorded')->assertFailed();
    }

    public function test_import_a_hand_rolled_error_events_table(): void
    {
        Schema::create('error_events', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('exception');
            $table->text('message');
            $table->string('file', 500)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        DB::table('error_events')->insert([
            ['fingerprint' => str_repeat('a', 64), 'exception' => 'Illuminate\Database\QueryException', 'message' => 'SQLSTATE[HY000]', 'file' => base_path('app/Models/Order.php'), 'line' => 12, 'occurrences' => 40, 'last_seen_at' => '2026-12-01 10:00:00', 'created_at' => '2026-11-01 09:00:00', 'updated_at' => '2026-12-01 10:00:00'],
            ['fingerprint' => str_repeat('b', 64), 'exception' => 'ErrorException', 'message' => 'Undefined index', 'file' => null, 'line' => null, 'occurrences' => 2, 'last_seen_at' => null, 'created_at' => '2026-11-02 09:00:00', 'updated_at' => '2026-11-02 09:00:00'],
        ]);

        $this->artisan('errors:import')->expectsOutputToContain('Imported 2 errors')->assertSuccessful();
        $this->artisan('errors:import')->expectsOutputToContain('Imported 0 errors, skipped 2 already there')->assertSuccessful();

        $issue = Issue::query()->where('fingerprint', str_repeat('a', 64))->firstOrFail();
        $this->assertSame('app/Models/Order.php', $issue->file);
        $this->assertSame(40, $issue->occurrences);
        $this->assertSame('2026-11-01 09:00:00', $issue->first_seen_at?->toDateTimeString());
        $this->assertSame('2026-12-01 10:00:00', $issue->last_seen_at?->toDateTimeString());
        $this->assertSame('2026-11-02 09:00:00', Issue::query()->where('fingerprint', str_repeat('b', 64))->firstOrFail()->last_seen_at?->toDateTimeString());

        $this->artisan('errors:import --table=nothing')->assertFailed();
    }

    public function test_import_as_resolved(): void
    {
        Schema::create('old_errors', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64);
            $table->string('exception');
            $table->text('message');
            $table->timestamps();
        });
        DB::table('old_errors')->insert(['fingerprint' => str_repeat('c', 64), 'exception' => 'Exception', 'message' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('errors:import --table=old_errors --status=resolved')->assertSuccessful();

        $this->assertSame(Issue::RESOLVED, Issue::query()->firstOrFail()->status);
    }

    public function test_import_a_table_without_an_id_and_long_fingerprints(): void
    {
        Schema::create('old_errors', function (Blueprint $table) {
            $table->string('fingerprint', 100);
            $table->string('exception');
            $table->text('message');
            $table->timestamps();
        });
        DB::table('old_errors')->insert([
            ['fingerprint' => str_repeat('d', 80), 'exception' => '', 'message' => "binary \x00 here\x07", 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->artisan('errors:import --table=old_errors')->expectsOutputToContain('Imported 1 error')->assertSuccessful();
        $this->artisan('errors:import --table=old_errors')->expectsOutputToContain('skipped 1 already there')->assertSuccessful();

        $issue = Issue::query()->firstOrFail();
        $this->assertSame(str_repeat('d', 64), $issue->fingerprint);
        $this->assertSame('Exception', $issue->exception);
        $this->assertTrue(mb_check_encoding($issue->message, 'UTF-8'));
        $this->assertStringNotContainsString("\x00", $issue->message);
    }
}
