<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\ErrorNotification;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class WorkflowTest extends TestCase
{
    private function ana(): GenericUser
    {
        return new GenericUser(['id' => 7, 'name' => 'Ana']);
    }

    /** @return list<string> */
    private function activity(Issue $issue): array
    {
        return $issue->activity()->orderBy('id')->pluck('type')->all();
    }

    public function test_resolved_in_the_next_release_stays_resolved_on_this_one(): void
    {
        config(['errors.release' => 'v1']);
        $this->reportNow(Failures::refund());
        Errors::resolveInNextRelease($this->onlyIssue(), $this->ana());

        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();
        $this->assertSame(Issue::RESOLVED, $issue->status);
        $this->assertSame('v1', $issue->resolved_release);
        $this->assertSame(2, $issue->occurrences);

        config(['errors.release' => 'v2']);
        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();
        $this->assertTrue($issue->isRegression());
        $this->assertSame(['resolved', 'regressed'], $this->activity($issue));
        $this->assertSame('Ana', $issue->activity()->first()?->user_name);
    }

    public function test_snoozed_for_occurrences_wakes_once_and_notifies(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test']]);
        $this->reportNow(Failures::refund());
        Errors::snooze($this->onlyIssue(), times: 3);

        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());
        $this->assertTrue($this->onlyIssue()->isSnoozed());
        $this->assertSame(1, $this->onlyIssue()->snooze_left);

        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();
        $this->assertFalse($issue->isSnoozed());
        $this->assertSame(['snoozed', 'woke'], $this->activity($issue));

        Notification::assertSentOnDemand(ErrorNotification::class, fn (ErrorNotification $n): bool => $n->kind === 'woke' && str_starts_with($n->title(), 'Awake again in Shop'));
        Notification::assertSentOnDemandTimes(ErrorNotification::class, 2);
    }

    public function test_snoozed_for_a_while_wakes_when_it_happens_after(): void
    {
        $this->reportNow(Failures::refund());
        Errors::snooze($this->onlyIssue(), Carbon::now()->addHour());

        $this->reportNow(Failures::refund());
        $this->assertTrue($this->onlyIssue()->isSnoozed());

        $this->travel(2)->hours();
        $this->reportNow(Failures::refund());
        $this->assertFalse($this->onlyIssue()->isSnoozed());
        $this->assertSame(['snoozed', 'woke'], $this->activity($this->onlyIssue()));
    }

    public function test_the_pages_assign_snooze_comment_and_list_them(): void
    {
        Gate::define('viewErrors', fn ($user = null): bool => true);
        $this->reportNow(Failures::refund());
        $this->reportNow(new LogicException('Basket is empty'));
        $issue = Issue::query()->where('exception', \RuntimeException::class)->firstOrFail();

        $this->actingAs($this->ana());
        $this->post("/errors/{$issue->id}/assign", ['to' => 'me'])->assertRedirect();
        $this->post("/errors/{$issue->id}/comment", ['body' => "Stripe's API <b>times out</b>\nlooking"])->assertRedirect();

        $this->get("/errors/{$issue->id}")
            ->assertOk()
            ->assertSee('Assigned to <strong>Ana</strong>', false)
            ->assertSee('&lt;b&gt;times out&lt;/b&gt;', false)
            ->assertSee('Unassign');
        $this->get('/errors?assigned=me')->assertSee('Card declined')->assertDontSee('Basket is empty');

        $this->post("/errors/{$issue->id}/snooze", ['for' => '24h'])->assertRedirect();
        $this->get('/errors')->assertDontSee('Card declined')->assertSee('Snoozed <span class="errors-muted">1</span>', false);
        $this->get('/errors?status=snoozed')->assertSee('Card declined');
        $this->post("/errors/{$issue->id}/snooze", ['for' => 'forever'])->assertStatus(422);

        $this->post("/errors/{$issue->id}/assign", ['to' => 'nobody']);
        $this->assertSame(['assigned', 'comment', 'snoozed', 'unassigned'], $this->activity($issue));
        $this->assertNull($issue->refresh()->assigned_to);
    }

    public function test_merging_moves_everything_and_counts_what_comes_next(): void
    {
        config(['errors.tags' => ['tenant']]);
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(500));
        [$refund, $charge] = Issue::query()->orderBy('id')->get()->all();

        Errors::comment($charge, 'Seen in the Stripe dashboard too');
        $into = Errors::merge($refund, $charge);

        $this->assertSame(1, Issue::query()->count());
        $this->assertSame(3, $into->occurrences);
        $this->assertSame(3, $into->occurrenceRecords()->count());
        $this->assertSame(3, (int) DB::table('error_counts')->where('issue_id', $into->id)->sum('count'));
        $this->assertSame(['comment', 'merged'], $this->activity($into));

        $this->reportNow(Failures::charge(900));
        $this->assertSame(1, Issue::query()->count());
        $this->assertSame(4, $this->onlyIssue()->occurrences);
    }

    public function test_the_list_resolves_and_merges_the_ticked_errors(): void
    {
        Gate::define('viewErrors', fn ($user = null): bool => true);
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(500));
        $this->reportNow(new LogicException('Basket is empty'));
        $ids = Issue::query()->orderBy('id')->pluck('id')->all();

        $this->get('/errors')->assertSee('form="errors-bulk"', false);

        $this->post('/errors/bulk', ['ids' => [$ids[2]], 'action' => 'resolve'])->assertRedirect();
        $this->assertSame(Issue::RESOLVED, Issue::query()->find($ids[2])?->status);

        $this->post('/errors/bulk', ['ids' => [$ids[0], $ids[1]], 'action' => 'merge'])->assertRedirect();
        $this->assertSame(2, Issue::query()->count());

        $this->post('/errors/bulk', ['ids' => [], 'action' => 'merge'])->assertStatus(422);
        $this->post('/errors/bulk', ['ids' => [$ids[0]], 'action' => 'delete'])->assertStatus(422);
    }

    public function test_the_console_resolves_in_the_next_release_and_merges(): void
    {
        config(['errors.release' => 'v1']);
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(500));
        [$a, $b] = Issue::query()->orderBy('id')->get()->all();

        $this->artisan('errors:resolve', ['issues' => [$a->id], '--next' => true])->assertSuccessful();
        $this->assertSame('v1', $a->refresh()->resolved_release);

        $this->artisan('errors:merge', ['into' => $a->id, 'others' => [$b->id]])->assertSuccessful();
        $this->assertSame(1, Issue::query()->count());
    }

    public function test_without_the_13_migration_it_all_still_works(): void
    {
        Schema::drop('error_aliases');
        Schema::drop('error_activity');
        Schema::table('error_issues', fn ($table) => $table->dropColumn(['assigned_to', 'assigned_name', 'snoozed_until', 'snooze_left', 'resolved_release']));
        $this->schemaChanged();
        Gate::define('viewErrors', fn ($user = null): bool => true);

        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();
        Errors::resolve($issue);
        Errors::snooze($issue, times: 3);
        $this->assertNull(Errors::comment($issue, 'Hello'));

        $this->get('/errors?status=resolved')->assertOk()->assertSee('Card declined')->assertDontSee('Snoozed');
        $this->get('/errors/'.$issue->id)->assertOk()->assertDontSee('id="activity"', false);

        $this->reportNow(Failures::refund());
        $this->assertTrue($this->onlyIssue()->isRegression());
    }
}
