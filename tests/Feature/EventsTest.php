<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Event;
use Ruvelo\Errors\Events\IssueAssigned;
use Ruvelo\Errors\Events\IssueIgnored;
use Ruvelo\Errors\Events\IssueReopened;
use Ruvelo\Errors\Events\IssueResolved;
use Ruvelo\Errors\Events\IssueSnoozed;
use Ruvelo\Errors\Events\IssueWoke;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class EventsTest extends TestCase
{
    public function test_working_on_an_error_fires_an_event_for_each_change(): void
    {
        Event::fake([IssueResolved::class, IssueIgnored::class, IssueReopened::class, IssueAssigned::class, IssueSnoozed::class]);
        $ana = new GenericUser(['id' => 7, 'name' => 'Ana']);
        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();

        Errors::resolve($issue, $ana);
        Event::assertDispatched(IssueResolved::class, fn (IssueResolved $e): bool => $e->issue->is($issue) && $e->by === $ana && $e->release === null);

        Errors::ignore($issue);
        Event::assertDispatched(IssueIgnored::class, fn (IssueIgnored $e): bool => $e->issue->is($issue) && $e->by === null);

        Errors::reopen($issue, $ana);
        Event::assertDispatched(IssueReopened::class, fn (IssueReopened $e): bool => $e->by === $ana);

        Errors::assign($issue, $ana);
        Errors::assign($issue, null, $ana);
        Event::assertDispatched(IssueAssigned::class, fn (IssueAssigned $e): bool => $e->assignee === $ana);
        Event::assertDispatched(IssueAssigned::class, fn (IssueAssigned $e): bool => $e->assignee === null && $e->by === $ana);

        Errors::snooze($issue, times: 2, by: $ana);
        Event::assertDispatched(IssueSnoozed::class, fn (IssueSnoozed $e): bool => $e->issue->is($issue) && $e->by === $ana);
    }

    public function test_resolved_in_the_next_release_carries_the_release(): void
    {
        Event::fake([IssueResolved::class]);
        config(['errors.release' => 'abc123']);
        $this->reportNow(Failures::refund());

        Errors::resolveInNextRelease($this->onlyIssue());

        Event::assertDispatched(IssueResolved::class, fn (IssueResolved $e): bool => $e->release === 'abc123');
    }

    public function test_a_snoozed_error_waking_fires_once(): void
    {
        Event::fake([IssueWoke::class]);
        $this->reportNow(Failures::refund());
        Errors::snooze($this->onlyIssue(), times: 2);

        $this->reportNow(Failures::refund());
        Event::assertNotDispatched(IssueWoke::class);

        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());
        Event::assertDispatchedTimes(IssueWoke::class, 1);
    }
}
