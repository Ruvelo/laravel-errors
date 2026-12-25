<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Illuminate\Support\Carbon;
use Ruvelo\Errors\Models\Issue;

/**
 * What happened to errors over the last days: how often, what's new,
 * what came back, what was resolved, and the most frequent.
 *
 * @internal
 */
final class Summary
{
    /**
     * @return array{days: int, from: Carbon, occurrences: int, open: int, new: int, back: int, resolved: int, top: list<array{issue: Issue, count: int}>}
     */
    public function of(int $days = 7): array
    {
        $days = max(1, min($days, 90));
        $from = Carbon::today()->subDays($days - 1);
        $db = (new Issue)->getConnection();

        $counts = $db->table('error_counts')
            ->where('day', '>=', $from->toDateString())
            ->groupBy('issue_id')
            ->selectRaw('issue_id, sum(count) as total')
            ->pluck('total', 'issue_id')
            ->map(fn ($total): int => (int) $total);

        $issues = Issue::query()->whereIn('id', $counts->keys()->all())->where('status', '!=', Issue::IGNORED)->get()->keyBy('id');

        $top = $counts->filter(fn (int $count, $id): bool => $issues->has($id))
            ->sortDesc()
            ->take(5)
            ->map(fn (int $count, $id): array => ['issue' => $issues->get($id), 'count' => $count])
            ->values()
            ->all();

        return [
            'days' => $days,
            'from' => $from,
            'occurrences' => (int) $counts->filter(fn (int $count, $id): bool => $issues->has($id))->sum(),
            'open' => Issue::query()->where('status', Issue::OPEN)->count(),
            'new' => Issue::query()->where('first_seen_at', '>=', $from)->where('status', '!=', Issue::IGNORED)->count(),
            'back' => Issue::query()->where('regressed_at', '>=', $from)->where('status', Issue::OPEN)->count(),
            'resolved' => Issue::query()->where('resolved_at', '>=', $from)->where('status', Issue::RESOLVED)->count(),
            'top' => array_values(array_filter($top, fn (array $row): bool => $row['issue'] instanceof Issue)),
        ];
    }

    /**
     * As plain lines: the console, Slack, Discord.
     *
     * @param  array{days: int, from: Carbon, occurrences: int, open: int, new: int, back: int, resolved: int, top: list<array{issue: Issue, count: int}>}  $summary
     * @return list<string>
     */
    public static function lines(array $summary): array
    {
        $lines = [
            sprintf(
                '%s %s in %d days · %d new · %d back again · %d resolved · %d open',
                number_format($summary['occurrences']),
                $summary['occurrences'] === 1 ? 'occurrence' : 'occurrences',
                $summary['days'],
                $summary['new'],
                $summary['back'],
                $summary['resolved'],
                $summary['open'],
            ),
        ];

        foreach ($summary['top'] as $row) {
            $lines[] = sprintf('%6s  %s: %s', number_format($row['count']), $row['issue']->shortException(), mb_strimwidth($row['issue']->message, 0, 90, '…'));
        }

        return $lines;
    }
}
