<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Notifications;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;
use Ruvelo\Errors\Models\Monitor;

/** A scheduled task that was missed, failed, got stuck, or is fine again. */
class MonitorNotification extends Notification
{
    /**
     * @param  'missed'|'failed'|'stuck'|'recovered'  $kind
     */
    public function __construct(public readonly Monitor $monitor, public readonly string $kind, public readonly string $what) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? array_keys($notifiable->routes) : ['mail'];
    }

    public function title(): string
    {
        return match ($this->kind) {
            'recovered' => 'Back to normal in ',
            'missed' => 'Missed in ',
            'stuck' => 'Stuck in ',
            default => 'Failing in ',
        }.config('app.name', 'Laravel').': '.$this->monitor->name;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->title())->line($this->monitor->name.' '.$this->what.'.');

        if ($this->kind !== 'recovered') {
            $mail->error();
        }

        if ($this->monitor->expression) {
            $mail->line('It runs on '.$this->monitor->expression.'.');
        }

        return Route::has('errors.crons') ? $mail->action('See the crons', route('errors.crons')) : $mail;
    }
}
