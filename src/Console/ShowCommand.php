<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Ruvelo\Errors\Errors;

final class ShowCommand extends IssueCommand
{
    /** @var string */
    protected $signature = 'errors:show {issue : Id or fingerprint}';

    /** @var string */
    protected $description = 'Show an error, with the trace of its latest occurrence';

    public function handle(Errors $errors): int
    {
        $issue = $this->findIssue($errors, $this->stringArgument('issue'));

        if ($issue === null) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->line('  <options=bold>'.$issue->exception.'</>');
        $this->line('  '.$issue->message);
        $this->newLine();

        $this->components->twoColumnDetail('Where', $issue->location() ?: '-');
        $this->components->twoColumnDetail('Status', $issue->isRegression() ? 'open (back again)' : $issue->status);
        $this->components->twoColumnDetail('Occurrences', (string) $issue->occurrences);
        $this->components->twoColumnDetail('First seen', (string) $issue->first_seen_at?->toDateTimeString());
        $this->components->twoColumnDetail('Last seen', (string) $issue->last_seen_at?->toDateTimeString());
        $this->components->twoColumnDetail('Last release', $issue->last_release ?? '-');

        $occurrence = $issue->occurrenceRecords()->orderByDesc('id')->first();

        if ($occurrence !== null) {
            $this->components->twoColumnDetail('Ran from', $occurrence->source ?? '-');
            $this->newLine();
            $this->line('  <options=bold>Stack trace</>');

            foreach (array_slice($occurrence->trace, 0, 25) as $frame) {
                $where = $frame['file'].($frame['line'] ? ':'.$frame['line'] : '');
                $this->line($frame['app'] ? "  <fg=yellow>{$where}</> {$frame['function']}" : "  <fg=gray>{$where} {$frame['function']}</>");
            }
        }

        $this->newLine();

        return self::SUCCESS;
    }
}
