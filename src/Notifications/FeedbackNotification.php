<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Notifications;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Feedback;
use Ruvelo\Errors\Models\Issue;

/** Someone who saw an error wrote about it. */
class FeedbackNotification extends Notification
{
    public function __construct(public readonly Issue $issue, public readonly Feedback $feedback) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? array_keys($notifiable->routes) : ['mail'];
    }

    public function title(): string
    {
        return 'Feedback in '.config('app.name', 'Laravel').': '.$this->issue->shortException();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $from = implode(' · ', array_filter([$this->feedback->name, $this->feedback->email]));
        $mail = (new MailMessage)->subject($this->title())
            ->line('“'.$this->feedback->comments.'”')
            ->line(($from !== '' ? $from : 'Someone').($this->feedback->url ? ', on '.$this->feedback->url : '').'.')
            ->line($this->issue->message);

        if ($this->feedback->email) {
            $mail->replyTo($this->feedback->email, $this->feedback->name);
        }

        $url = Errors::url($this->issue);

        return $url === null ? $mail : $mail->action('See the error', $url);
    }
}
