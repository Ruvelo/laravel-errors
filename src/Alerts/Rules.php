<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Alerts;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Ruvelo\Errors\Capture\Report;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifier;
use Ruvelo\Errors\Workflow;

/**
 * The alert rules of errors.alerts, checked as each error is written:
 * "more than 100 times in an hour", "five times its usual rate", "hit 50
 * people". A rule alerts once per error per window (the hour, the day, or
 * ever for people), however many processes write at once.
 *
 * @internal
 */
final class Rules
{
    public function __construct(
        private readonly Repository $cache,
        private readonly Notifier $notifier,
        private readonly Workflow $workflow,
    ) {}

    public function check(Issue $issue, Report $report): void
    {
        $rules = config('errors.alerts', []);

        if (! is_array($rules) || $rules === [] || ! $issue->isOpen() || $issue->isSnoozed()) {
            return;
        }

        $hour = null;
        $now = $report->at;

        foreach (array_values($rules) as $i => $rule) {
            if (! is_array($rule) || (isset($rule['environment']) && $rule['environment'] !== ($report->occurrence['environment'] ?? null))) {
                continue;
            }

            if (isset($rule['occurrences']) && (int) $rule['occurrences'] > 0) {
                $limit = (int) $rule['occurrences'];

                if (($rule['per'] ?? 'hour') === 'day') {
                    if ($this->today($issue, $now) >= $limit) {
                        $this->fire($issue, $i, $now->format('Ymd'), 86400, number_format($limit).' times or more today');
                    }
                } elseif (($hour ??= $this->hour($issue, $report)) >= $limit) {
                    $this->fire($issue, $i, $now->format('YmdH'), 3600, number_format($limit).' times or more in an hour');
                }
            } elseif (isset($rule['spike']) && (float) $rule['spike'] > 1) {
                $hour ??= $this->hour($issue, $report);

                // A spike needs a usual rate: errors a day old or more.
                if ($hour >= 10 && $issue->first_seen_at !== null && $issue->first_seen_at->lte($now->copy()->subDay())) {
                    $usual = $this->usualHour($issue, $now);
                    $limit = max(10, (int) ceil((float) $rule['spike'] * $usual));

                    if ($hour >= $limit) {
                        $this->fire($issue, $i, $now->format('YmdH'), 3600, number_format($hour).' times this hour, '.round($hour / max($usual, 0.01)).'× its usual rate');
                    }
                }
            } elseif (isset($rule['users']) && (int) $rule['users'] > 0) {
                $users = (int) Issue::query()->whereKey($issue->getKey())->value('users');

                if ($users >= (int) $rule['users']) {
                    $this->fire($issue, $i, 'ever', 90 * 86400, 'to '.number_format((int) $rule['users']).' people or more');
                }
            }
        }
    }

    /** Occurrences this hour, counted in the cache. */
    private function hour(Issue $issue, Report $report): int
    {
        $key = 'ruvelo-errors:hour:'.$issue->id.':'.$report->at->format('YmdH');
        $this->cache->add($key, 0, 7200);

        return (int) $this->cache->increment($key, $report->count);
    }

    private function today(Issue $issue, Carbon $now): int
    {
        return (int) $issue->getConnection()->table('error_counts')
            ->where('issue_id', $issue->id)
            ->where('day', $now->toDateString())
            ->value('count');
    }

    /** Occurrences an hour over the last 7 days, today left out. */
    private function usualHour(Issue $issue, Carbon $now): float
    {
        $total = (int) $issue->getConnection()->table('error_counts')
            ->where('issue_id', $issue->id)
            ->where('day', '>=', $now->copy()->subDays(7)->toDateString())
            ->where('day', '<', $now->toDateString())
            ->sum('count');

        return $total / 168;
    }

    private function fire(Issue $issue, int $rule, string $window, int $ttl, string $reason): void
    {
        if (! $this->cache->add('ruvelo-errors:alert:'.$issue->id.':'.$rule.':'.$window, 1, $ttl)) {
            return;
        }

        $this->workflow->log($issue, 'alert', null, $reason);
        $this->notifier->notify($issue, 'alert', $reason);
    }
}
