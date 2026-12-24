<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Notifications;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Inbox\Inbox;

/**
 * A new error, or one that came back after it was resolved.
 *
 * toArray() returns `title`, `body`, `url`, `icon` and `kind`: the shape
 * ruvelo/laravel-inbox shows without any setup. With laravel-inbox
 * installed, via() also respects the person's inbox preferences.
 */
class ErrorNotification extends Notification
{
    /**
     * @param  'new'|'regression'  $kind
     */
    public function __construct(public readonly Issue $issue, public readonly string $kind) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return array_keys($notifiable->routes);
        }

        $channels = array_values(array_filter((array) config('errors.notifications.channels', ['mail']), is_string(...)));

        if ($notifiable instanceof Model && class_exists(Inbox::class)) {
            return Inbox::filterChannels($notifiable, static::class, $channels);
        }

        return $channels;
    }

    public function title(): string
    {
        $app = (string) config('app.name', 'Laravel');

        return ($this->kind === 'regression' ? 'Back again in ' : 'New error in ').$app.': '.$this->issue->shortException();
    }

    /**
     * @return array{title: string, body: string, url: string|null, icon: string, kind: string, issue_id: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => mb_strimwidth($this->issue->message, 0, 300, '…'),
            'url' => Errors::url($this->issue),
            'icon' => 'alert',
            'kind' => $this->kind,
            'issue_id' => $this->issue->id,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->error()
            ->subject($this->title())
            ->line(self::literal(mb_strimwidth($this->issue->message, 0, 1000, '…')));

        if ($this->issue->location() !== '') {
            $mail->line('In '.self::literal($this->issue->location()));
        }

        $mail->line($this->kind === 'regression'
            ? 'It was resolved, and happened again'.($this->issue->last_release ? ' on release '.self::literal($this->issue->last_release) : '').'.'
            : 'First seen '.$this->issue->first_seen_at?->toDayDateTimeString().'.');

        $url = Errors::url($this->issue);

        return $url === null ? $mail : $mail->action('See the error', $url);
    }

    /**
     * Mail lines are Markdown: an error's message is shown as written, not
     * read as links, emphasis or headings (app_name_here, [x](https://…)).
     */
    private static function literal(string $text): string
    {
        $text = (string) preg_replace('/[\\\\`*_\[\]<>|~]/', '\\\\$0', $text);

        // A list or a heading only at the start of a line.
        return (string) preg_replace('/^(\s*)(#|[-+]|\d+(?=[.)]))/m', '$1\\\\$2', $text);
    }
}
