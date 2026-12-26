<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Ruvelo\Errors\Models\Issue;

/**
 * An ErrorNotification sent by a queue worker: what's used when
 * errors.notifications.queue is set (true for the default queue, or a
 * queue's name). It says the same, and is stored and filtered by inbox
 * preferences as an ErrorNotification.
 */
class QueuedErrorNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  'new'|'regression'|'woke'|'alert'  $kind
     */
    public function __construct(public Issue $issue, public string $kind, public ?string $reason = null) {}

    public function notification(): ErrorNotification
    {
        return new ErrorNotification($this->issue, $this->kind, $this->reason);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->notification()->via($notifiable);
    }

    public function databaseType(object $notifiable): string
    {
        return ErrorNotification::class;
    }

    public function title(): string
    {
        return $this->notification()->title();
    }

    public function summary(): string
    {
        return $this->notification()->summary();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->notification()->payload();
    }

    /**
     * @return array{title: string, body: string, url: string|null, icon: string, kind: string, reason: string|null, issue_id: int}
     */
    public function toArray(object $notifiable): array
    {
        return $this->notification()->toArray($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->notification()->toMail($notifiable);
    }
}
