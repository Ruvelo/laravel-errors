<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Ruvelo\Errors\Errors;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

final class ShowCommand extends IssueCommand
{
    /** @var string */
    protected $signature = 'errors:show {issue : Id or fingerprint} {--json : As JSON, with the latest occurrence}';

    /** @var string */
    protected $description = 'Show an error, with the trace of its latest occurrence';

    public function handle(Errors $errors): int
    {
        $issue = $this->findIssue($errors, $this->stringArgument('issue'));

        if ($issue === null) {
            return self::FAILURE;
        }

        $occurrence = $issue->occurrenceRecords()->orderByDesc('id')->first();

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode([
                'id' => $issue->id,
                'fingerprint' => $issue->fingerprint,
                'exception' => $issue->exception,
                'message' => $issue->message,
                'where' => $issue->location(),
                'status' => $issue->status,
                'regressed' => $issue->isRegression(),
                'occurrences' => $issue->occurrences,
                'users' => (int) ($issue->users ?? 0),
                'first_seen' => $issue->first_seen_at?->toIso8601String(),
                'last_seen' => $issue->last_seen_at?->toIso8601String(),
                'last_release' => $issue->last_release,
                'assigned' => $issue->assigned_name,
                'snoozed' => $issue->isSnoozed() ? $issue->snoozeText() : null,
                'resolved_release' => $issue->resolved_release,
                'url' => Errors::url($issue),
                'latest' => $occurrence === null ? null : [
                    'at' => $occurrence->created_at?->toIso8601String(),
                    'source' => $occurrence->source,
                    'release' => $occurrence->release,
                    'environment' => $occurrence->environment,
                    'user_id' => $occurrence->user_id,
                    'request' => $occurrence->request,
                    'context' => $occurrence->context,
                    'tags' => $occurrence->tags,
                    'breadcrumbs' => $occurrence->breadcrumbs,
                    'trace' => $occurrence->trace,
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        // What was stored is shown as it is, never read as console tags.
        $e = OutputFormatter::escape(...);

        $this->newLine();
        $this->line('  <options=bold>'.$e($issue->exception).'</>');
        $this->line('  '.$e($issue->message));
        $this->newLine();

        $this->components->twoColumnDetail('Where', $e($issue->location() ?: '-'));
        $this->components->twoColumnDetail('Status', $issue->isRegression() ? 'open (back again)' : $issue->status);
        $this->components->twoColumnDetail('Occurrences', (string) $issue->occurrences);

        if (($issue->users ?? 0) > 0) {
            $this->components->twoColumnDetail('People', (string) $issue->users);
        }
        $this->components->twoColumnDetail('First seen', (string) $issue->first_seen_at?->toDateTimeString());
        $this->components->twoColumnDetail('Last seen', (string) $issue->last_seen_at?->toDateTimeString());
        $this->components->twoColumnDetail('Last release', $e($issue->last_release ?? '-'));

        if ($issue->assigned_name !== null) {
            $this->components->twoColumnDetail('Assigned to', $e($issue->assigned_name));
        }

        if ($issue->isSnoozed()) {
            $this->components->twoColumnDetail('Snoozed', $e($issue->snoozeText()));
        }

        if ($occurrence !== null) {
            $this->components->twoColumnDetail('Ran from', $e($occurrence->source ?? '-'));
            $this->newLine();
            $this->line('  <options=bold>Stack trace</>');

            foreach (array_slice($occurrence->trace, 0, 25) as $frame) {
                $where = $e($frame['file'].($frame['line'] ? ':'.$frame['line'] : ''));
                $function = $e((string) $frame['function']);
                $this->line($frame['app'] ? "  <fg=yellow>{$where}</> {$function}" : "  <fg=gray>{$where} {$function}</>");
            }
        }

        $this->newLine();

        return self::SUCCESS;
    }
}
