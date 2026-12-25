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
 * A new error, one that came back after it was resolved, one that woke
 * from its snooze, or one an alert rule caught (with the rule as $reason).
 *
 * toArray() returns `title`, `body`, `url`, `icon` and `kind`: the shape
 * ruvelo/laravel-inbox shows without any setup. With laravel-inbox
 * installed, via() also respects the person's inbox preferences.
 */
class ErrorNotification extends Notification
{
    /**
     * @param  'new'|'regression'|'woke'|'alert'  $kind
     */
    public function __construct(public readonly Issue $issue, public readonly string $kind, public readonly ?string $reason = null) {}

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

        return match ($this->kind) {
            'regression' => 'Back again in ',
            'woke' => 'Awake again in ',
            'alert' => 'Alert in ',
            default => 'New error in ',
        }.$app.': '.$this->issue->shortException();
    }

    /** The message and what this is about, in a few lines: for Slack and Discord. */
    public function summary(): string
    {
        return mb_strimwidth($this->issue->message, 0, 1000, '…')
            .($this->issue->location() !== '' ? "\nin ".$this->issue->location() : '')
            ."\n".$this->why();
    }

    /**
     * What a webhook receives.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'kind' => $this->kind,
            'reason' => $this->reason,
            'app' => (string) config('app.name', 'Laravel'),
            'environment' => (string) config('app.env', 'production'),
            'issue' => [
                'id' => $this->issue->id,
                'fingerprint' => $this->issue->fingerprint,
                'exception' => $this->issue->exception,
                'message' => $this->issue->message,
                'where' => $this->issue->location(),
                'status' => $this->issue->status,
                'occurrences' => $this->issue->occurrences,
                'users' => (int) ($this->issue->users ?? 0),
                'first_seen' => $this->issue->first_seen_at?->toIso8601String(),
                'last_seen' => $this->issue->last_seen_at?->toIso8601String(),
                'last_release' => $this->issue->last_release,
                'url' => Errors::url($this->issue),
            ],
        ];
    }

    private function why(): string
    {
        return match ($this->kind) {
            'regression' => 'It was resolved, and happened again'.($this->issue->last_release ? ' on release '.$this->issue->last_release : '').'.',
            'woke' => 'It was snoozed, and '.($this->reason ?? 'it happened again').'.',
            'alert' => 'It happened '.($this->reason ?? 'more than the alert allows').'. '.number_format($this->issue->occurrences).' times in all.',
            default => 'First seen '.$this->issue->first_seen_at?->toDayDateTimeString().'.',
        };
    }

    /**
     * @return array{title: string, body: string, url: string|null, icon: string, kind: string, reason: string|null, issue_id: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => mb_strimwidth($this->issue->message, 0, 300, '…'),
            'url' => Errors::url($this->issue),
            'icon' => 'alert',
            'kind' => $this->kind,
            'reason' => $this->reason,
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

        $mail->line(self::literal($this->why()));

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
