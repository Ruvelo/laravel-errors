<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Notifications;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Issue;

/** The week's errors (errors:summary), by mail. */
class SummaryNotification extends Notification
{
    /**
     * @param  array{days: int, from: Carbon, occurrences: int, open: int, new: int, back: int, resolved: int, top: list<array{issue: Issue, count: int}>}  $summary
     */
    public function __construct(public readonly array $summary) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? array_keys($notifiable->routes) : ['mail'];
    }

    public function title(): string
    {
        return 'Errors in '.config('app.name', 'Laravel').': the last '.$this->summary['days'].' days';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $s = $this->summary;
        $mail = (new MailMessage)
            ->subject($this->title())
            ->line(sprintf('%s %s · %d new · %d back again · %d resolved · %d open now.', number_format($s['occurrences']), $s['occurrences'] === 1 ? 'occurrence' : 'occurrences', $s['new'], $s['back'], $s['resolved'], $s['open']));

        if ($s['top'] === []) {
            return $mail->line('A quiet week: nothing happened.');
        }

        $mail->line('The most frequent:');

        foreach ($s['top'] as $row) {
            $mail->line(number_format($row['count']).' × '.self::literal($row['issue']->shortException().': '.mb_strimwidth($row['issue']->message, 0, 120, '…')));
        }

        $url = Errors::url($s['top'][0]['issue']);

        return $url === null ? $mail : $mail->action('See the errors', (string) preg_replace('~/\d+$~', '', $url));
    }

    private static function literal(string $text): string
    {
        return (string) preg_replace('/[\\\\`*_\[\]<>|~#]/', '\\\\$0', $text);
    }
}
