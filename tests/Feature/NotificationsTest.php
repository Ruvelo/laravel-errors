<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\ErrorNotification;
use Ruvelo\Errors\Notifications\QueuedErrorNotification;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class NotificationsTest extends TestCase
{
    public function test_nobody_to_tell_sends_nothing(): void
    {
        Notification::fake();

        $this->reportNow(Failures::refund());

        Notification::assertNothingSent();
        $this->assertNull($this->onlyIssue()->notified_at);
    }

    public function test_a_new_error_mails_the_addresses(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test', 'dev@shop.test']]);

        $this->reportNow(Failures::refund());

        Notification::assertSentOnDemand(ErrorNotification::class, function (ErrorNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
            $mail = $notification->toMail($notifiable);

            return $channels === ['mail']
                && $notifiable->routes['mail'] === ['ops@shop.test', 'dev@shop.test']
                && $notification->kind === 'new'
                && $mail->subject === 'New error in Shop: RuntimeException';
        });
    }

    public function test_more_of_the_same_error_does_not_notify_again(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test']]);

        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());

        Notification::assertSentOnDemandTimes(ErrorNotification::class, 1);
    }

    public function test_a_regression_notifies_even_within_the_cooldown(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test'], 'errors.notifications.cooldown_minutes' => 60]);

        $this->reportNow(Failures::refund());
        Errors::resolve($this->onlyIssue());

        // Someone said it was fixed; back ten minutes later is news. Each
        // mail takes someone resolving it, so this can't flood.
        $this->travel(10)->minutes();
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::refund());

        Notification::assertSentOnDemandTimes(ErrorNotification::class, 2);
        Notification::assertSentOnDemand(ErrorNotification::class, fn (ErrorNotification $n): bool => $n->kind === 'regression' && str_starts_with($n->title(), 'Back again in Shop'));
        $this->assertTrue($this->onlyIssue()->isRegression());
    }

    public function test_ignoring_or_reopening_keeps_the_cooldown(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test']]);

        $this->reportNow(Failures::refund());
        Errors::ignore($this->onlyIssue());
        Errors::reopen($this->onlyIssue());
        $this->reportNow(Failures::refund());

        Notification::assertSentOnDemandTimes(ErrorNotification::class, 1);
    }

    public function test_the_mail_shows_the_message_as_written(): void
    {
        $issue = Issue::query()->forceCreate(['fingerprint' => str_repeat('e', 64), 'exception' => 'RuntimeException', 'message' => 'No [rate](https://evil.test) for shipping_zone_id *EU*', 'file' => 'app/Shipping/rate_table.php', 'line' => 9, 'status' => Issue::OPEN, 'first_seen_at' => now()]);

        $html = (string) (new ErrorNotification($issue, 'new'))->toMail(new AnonymousNotifiable)->render();

        $this->assertStringNotContainsString('href="https://evil.test"', $html);
        $this->assertStringNotContainsString('<em>', $html);
        $this->assertStringContainsString('shipping_zone_id *EU*', $html);
        $this->assertStringContainsString('app/Shipping/rate_table.php:9', $html);
    }

    public function test_users_of_the_app_get_it_on_their_channels(): void
    {
        Notification::fake();
        config(['errors.notifications.channels' => ['database']]);
        $admin = new NotifiableUser(['id' => 1]);

        Errors::notifyUsing(fn (Issue $issue, string $kind): array => [$admin]);

        $this->reportNow(Failures::refund());

        Notification::assertSentTo($admin, ErrorNotification::class, function (ErrorNotification $notification, array $channels) use ($admin): bool {
            $data = $notification->toArray($admin);

            return $channels === ['database'] && $data['title'] === 'New error in Shop: RuntimeException' && $data['body'] === 'Card declined' && $data['kind'] === 'new';
        });
    }

    public function test_by_default_the_notification_is_sent_at_once(): void
    {
        Queue::fake();
        config(['errors.notifications.mail' => ['ops@shop.test']]);

        $this->reportNow(Failures::refund());

        Queue::assertNothingPushed();
    }

    public function test_with_a_queue_name_it_is_queued_there(): void
    {
        Queue::fake();
        config(['errors.notifications.mail' => ['ops@shop.test'], 'errors.notifications.queue' => 'alerts']);

        $this->reportNow(Failures::refund());

        Queue::assertPushedOn('alerts', SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof QueuedErrorNotification
            && $job->notification->kind === 'new');
    }

    public function test_queued_it_survives_the_trip_through_the_queue(): void
    {
        Mail::fake();
        config(['errors.notifications.mail' => ['ops@shop.test'], 'errors.notifications.queue' => true, 'queue.default' => 'sync']);

        $this->reportNow(Failures::refund());

        $job = unserialize(serialize(new SendQueuedNotifications([(new AnonymousNotifiable)->route('mail', 'ops@shop.test')], new QueuedErrorNotification($this->onlyIssue(), 'new'))));
        $this->assertInstanceOf(QueuedErrorNotification::class, $job->notification);
        $this->assertTrue($job->notification->issue->is($this->onlyIssue()));
        $this->assertSame('New error in Shop: RuntimeException', $job->notification->title());
        $this->assertSame(ErrorNotification::class, $job->notification->databaseType(new AnonymousNotifiable));
    }

    public function test_a_failing_mailer_does_not_break_recording(): void
    {
        config(['errors.notifications.mail' => ['ops@shop.test'], 'mail.default' => 'nowhere', 'mail.mailers.nowhere' => ['transport' => 'nope']]);

        $this->reportNow(Failures::refund());

        $this->assertSame(1, $this->onlyIssue()->occurrences);
    }
}

final class NotifiableUser extends GenericUser
{
    use Notifiable;

    public function getKey(): mixed
    {
        return $this->getAuthIdentifier();
    }
}
