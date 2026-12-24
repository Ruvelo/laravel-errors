<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Illuminate\Console\Command;
use Ruvelo\Errors\Models\Issue;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

final class ListCommand extends Command
{
    use ReadsInput;

    /** @var string */
    protected $signature = 'errors:list {--status=open : open, resolved, ignored or all} {--limit=20} {--json : As JSON}';

    /** @var string */
    protected $description = 'List recorded errors, most recently seen first';

    public function handle(): int
    {
        $status = $this->stringOption('status');

        if (! in_array($status, [...Issue::STATUSES, 'all'], true)) {
            $this->components->error('--status is open, resolved, ignored or all.');

            return self::FAILURE;
        }

        $issues = Issue::query()
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->orderByDesc('last_seen_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($issues->map(fn (Issue $issue): array => [
                'id' => $issue->id,
                'fingerprint' => $issue->fingerprint,
                'exception' => $issue->exception,
                'message' => $issue->message,
                'where' => $issue->location(),
                'status' => $issue->status,
                'occurrences' => $issue->occurrences,
                'last_seen' => $issue->last_seen_at?->toIso8601String(),
            ])->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($issues->isEmpty()) {
            $this->components->info($status === 'open' ? 'No open errors.' : 'No errors.');

            return self::SUCCESS;
        }

        $this->table(['#', 'Error', 'Where', 'Count', 'Last seen', 'Status'], $issues->map(fn (Issue $issue): array => [
            $issue->id,
            OutputFormatter::escape($issue->shortException().': '.mb_strimwidth($issue->message, 0, 60, '…')),
            OutputFormatter::escape(mb_strimwidth($issue->location(), 0, 50, '…')),
            $issue->occurrences,
            $issue->last_seen_at?->diffForHumans(short: true),
            $issue->isRegression() ? 'back again' : $issue->status,
        ])->all());

        return self::SUCCESS;
    }
}
