<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Monitor;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Schema;

final class PruneCommand extends Command
{
    /** @var string */
    protected $signature = 'errors:prune';

    /** @var string */
    protected $description = 'Delete old occurrences, and resolved or ignored errors not seen for a while (runs daily)';

    public function handle(): int
    {
        $occurrenceDays = max(1, (int) config('errors.prune.occurrences_after_days', 30));
        $issueDays = max(1, (int) config('errors.prune.issues_after_days', 90));

        $occurrences = Occurrence::query()->where('created_at', '<', Carbon::now()->subDays($occurrenceDays))->delete();

        $issues = Issue::query()
            ->whereIn('status', [Issue::RESOLVED, Issue::IGNORED])
            ->where('last_seen_at', '<', Carbon::now()->subDays($issueDays))
            ->get();

        foreach ($issues as $issue) {
            $issue->getConnection()->table('error_counts')->where('issue_id', $issue->id)->delete();
            $issue->occurrenceRecords()->delete();
            $issue->delete();
        }

        $counts = (new Issue)->getConnection()->table('error_counts')
            ->where('day', '<', Carbon::today()->subDays(max(90, $issueDays))->toDateString())
            ->delete();

        // Tasks no longer in the schedule: not seen for 30 days.
        if (Schema::has('error_monitors')) {
            Monitor::query()->where('updated_at', '<', Carbon::now()->subDays(30))->delete();
        }

        $this->components->info(sprintf('Pruned %d occurrences, %d errors and %d daily counts.', $occurrences, $issues->count(), $counts));

        return self::SUCCESS;
    }
}
