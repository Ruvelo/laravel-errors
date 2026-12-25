<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Illuminate\Console\Command;
use Illuminate\Notifications\AnonymousNotifiable;
use Ruvelo\Errors\Alerts\Hooks;
use Ruvelo\Errors\Notifications\SummaryNotification;
use Ruvelo\Errors\Summary;
use Symfony\Component\Console\Output\OutputInterface;

final class SummaryCommand extends Command
{
    use ReadsInput;

    /** @var string */
    protected $signature = 'errors:summary {--days=7 : How many days back} {--print : Show it here, send nothing}';

    /** @var string */
    protected $description = 'Send a summary of the last days of errors to the notification channels';

    public function handle(Summary $summaries, Hooks $hooks): int
    {
        $summary = $summaries->of((int) $this->stringOption('days'));
        $lines = Summary::lines($summary);

        if ($this->option('print')) {
            foreach ($lines as $line) {
                $this->output->writeln('  '.$line, OutputInterface::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        $notification = new SummaryNotification($summary);
        $mail = array_values(array_filter((array) config('errors.notifications.mail', []), fn ($address): bool => is_string($address) && $address !== ''));

        if ($mail === [] && ! $hooks->any()) {
            $this->components->warn('Nowhere to send it: set ERRORS_NOTIFY_MAIL, or a Slack, Discord or webhook URL. --print shows it here.');

            return self::FAILURE;
        }

        if ($mail !== []) {
            (new AnonymousNotifiable)->route('mail', $mail)->notify($notification);
        }

        if ($hooks->any()) {
            $hooks->send($notification->title(), implode("\n", $lines), null, [
                'kind' => 'summary',
                'app' => (string) config('app.name', 'Laravel'),
                'summary' => ['top' => array_map(fn (array $row): array => ['id' => $row['issue']->id, 'exception' => $row['issue']->exception, 'message' => $row['issue']->message, 'count' => $row['count']], $summary['top'])]
                    + array_diff_key($summary, ['top' => 0, 'from' => 0]) + ['from' => $summary['from']->toDateString()],
            ]);
        }

        $this->components->info('Summary sent.');

        return self::SUCCESS;
    }
}
