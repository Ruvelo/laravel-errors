<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Ruvelo\Errors\Notifications\ErrorNotification;
use Ruvelo\Errors\Notifications\SummaryNotification;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class AlertsTest extends TestCase
{
    private function hooks(): void
    {
        config([
            'errors.notifications.slack' => 'https://hooks.slack.test/T1',
            'errors.notifications.discord' => 'https://discord.test/api/webhooks/1',
            'errors.notifications.webhook' => 'https://ops.shop.test/errors',
            'errors.notifications.webhook_secret' => 'whsec',
        ]);
        Http::fake(['*' => Http::response('ok')]);
    }

    public function test_a_new_error_goes_to_slack_discord_and_a_signed_webhook(): void
    {
        $this->hooks();

        $this->reportNow(new \RuntimeException('Card <declined> & @everyone ```'));

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://hooks.slack.test/T1'
            && str_starts_with($r['text'], '*New error in Shop: RuntimeException*')
            && str_contains($r['text'], 'Card &lt;declined&gt; &amp; @everyone'));
        Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://discord.test')
            && $r['allowed_mentions'] === ['parse' => []]
            && ! str_contains($r['embeds'][0]['description'], "```\n```"));
        Http::assertSent(function (Request $r): bool {
            if ($r->url() !== 'https://ops.shop.test/errors') {
                return false;
            }

            $expected = 'sha256='.hash_hmac('sha256', $r->header('X-Errors-Timestamp')[0].'.'.$r->body(), 'whsec');

            return $r->header('X-Errors-Signature')[0] === $expected
                && $r['kind'] === 'new'
                && $r['issue']['exception'] === 'RuntimeException';
        });
    }

    public function test_a_hook_that_fails_is_a_log_line_and_the_error_is_kept(): void
    {
        config(['errors.notifications.slack' => 'https://hooks.slack.test/T1']);
        Http::fake(fn () => throw new ConnectionException('timed out'));
        Log::spy();

        $this->reportNow(Failures::refund());

        $this->assertSame(1, $this->onlyIssue()->occurrences);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Ruvelo Errors could not send to Slack')->once();
    }

    public function test_a_url_that_isnt_one_is_left_alone(): void
    {
        config(['errors.notifications.slack' => 'not a url', 'errors.notifications.webhook' => 'file:///etc/passwd']);
        Http::fake();

        $this->reportNow(Failures::refund());

        Http::assertNothingSent();
    }

    public function test_a_rule_alerts_once_per_window(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test'], 'errors.alerts' => [['occurrences' => 3, 'per' => 'hour']]]);

        foreach (range(1, 8) as $i) {
            $this->reportNow(Failures::refund());
        }

        Notification::assertSentOnDemand(ErrorNotification::class, fn (ErrorNotification $n): bool => $n->kind === 'alert' && $n->reason === '3 times or more in an hour');
        Notification::assertSentOnDemandTimes(ErrorNotification::class, 2); // new, then the alert

        $this->travel(1)->hours();
        foreach (range(1, 3) as $i) {
            $this->reportNow(Failures::refund());
        }
        Notification::assertSentOnDemandTimes(ErrorNotification::class, 3);
        $this->assertSame(['alert', 'alert'], $this->onlyIssue()->activity()->pluck('type')->all());
    }

    public function test_rules_for_a_day_for_people_and_for_one_environment(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test'], 'errors.alerts' => [
            ['occurrences' => 2, 'per' => 'day', 'environment' => 'production'],
            ['users' => 2],
        ]]);

        foreach ([1, 2, 2] as $user) {
            $this->actingAs(new GenericUser(['id' => $user]));
            $this->reportNow(Failures::refund());
        }

        Notification::assertSentOnDemand(ErrorNotification::class, fn (ErrorNotification $n): bool => $n->reason === 'to 2 people or more');
        Notification::assertSentOnDemandTimes(ErrorNotification::class, 2); // not the day rule: this is "testing"
    }

    public function test_a_spike_is_against_the_usual_rate(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test'], 'errors.alerts' => [['spike' => 5]]]);
        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();
        $issue->forceFill(['first_seen_at' => Carbon::now()->subDays(8)])->save();
        foreach (range(1, 7) as $day) {
            DB::table('error_counts')->insert(['issue_id' => $issue->id, 'day' => Carbon::today()->subDays($day)->toDateString(), 'count' => 48]);
        }

        // Usual: 2 an hour; five times that is 10, the least a spike can be. One so far this hour.
        foreach (range(1, 8) as $i) {
            $this->reportNow(Failures::refund());
        }
        Notification::assertSentOnDemandTimes(ErrorNotification::class, 1);

        $this->reportNow(Failures::refund());
        Notification::assertSentOnDemand(ErrorNotification::class, fn (ErrorNotification $n): bool => $n->kind === 'alert' && str_contains((string) $n->reason, '5× its usual rate'));
    }

    public function test_no_rules_no_alerts(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test']]);

        foreach (range(1, 20) as $i) {
            $this->reportNow(Failures::refund());
        }

        Notification::assertSentOnDemandTimes(ErrorNotification::class, 1);
    }

    public function test_the_summary(): void
    {
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(500));

        $this->artisan('errors:summary', ['--print' => true])
            ->expectsOutputToContain('3 occurrences in 7 days · 2 new · 0 back again · 0 resolved · 2 open')
            ->expectsOutputToContain('2  RuntimeException: Card declined')
            ->assertSuccessful();

        $this->artisan('errors:summary')->assertFailed();

        Notification::fake();
        $this->hooks();
        config(['errors.notifications.mail' => ['ops@shop.test']]);
        $this->artisan('errors:summary')->assertSuccessful();

        Notification::assertSentOnDemand(SummaryNotification::class, fn (SummaryNotification $n, array $channels, $notifiable): bool => $n->toMail($notifiable)->subject === 'Errors in Shop: the last 7 days');
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://ops.shop.test/errors' && $r['kind'] === 'summary' && $r['summary']['occurrences'] === 3);
    }

    public function test_the_weekly_summary_is_not_scheduled_unless_asked(): void
    {
        $names = collect($this->app->make(Schedule::class)->events())->map(fn ($event) => $event->description)->all();

        $this->assertContains('errors:prune', $names);
        $this->assertNotContains('errors:summary', $names);
    }
}
