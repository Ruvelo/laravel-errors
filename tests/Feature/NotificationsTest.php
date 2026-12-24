<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Notification;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\ErrorNotification;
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

    public function test_a_regression_notifies_once_the_cooldown_has_passed(): void
    {
        Notification::fake();
        config(['errors.notifications.mail' => ['ops@shop.test'], 'errors.notifications.cooldown_minutes' => 60]);

        $this->reportNow(Failures::refund());
        Errors::resolve($this->onlyIssue());

        // Back within the hour: counted, reopened, not mailed twice.
        $this->reportNow(Failures::refund());
        Notification::assertSentOnDemandTimes(ErrorNotification::class, 1);
        $this->assertTrue($this->onlyIssue()->isRegression());

        Errors::resolve($this->onlyIssue());
        $this->travel(61)->minutes();
        $this->reportNow(Failures::refund());

        Notification::assertSentOnDemandTimes(ErrorNotification::class, 2);
        Notification::assertSentOnDemand(ErrorNotification::class, fn (ErrorNotification $n): bool => $n->kind === 'regression' && str_starts_with($n->title(), 'Back again in Shop'));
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
