<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Issue;

final class IssuesController extends Controller
{
    private const DAYS = 14;

    /** The list's "seen in the last…" choices, in hours. */
    private const PERIODS = ['24h' => 24, '7d' => 168, '30d' => 720];

    public function index(Request $request, Errors $errors): Response
    {
        $status = (string) $request->query('status', Issue::OPEN);
        $status = in_array($status, [...Issue::STATUSES, 'all'], true) ? $status : Issue::OPEN;
        $search = trim((string) $request->query('q', ''));
        $tagged = $this->hasTags();
        $sort = match ($request->query('sort')) {
            'count' => 'occurrences',
            'users' => $tagged ? 'users' : 'last_seen_at',
            default => 'last_seen_at',
        };
        $period = (string) $request->query('period', '');
        $hours = self::PERIODS[$period] ?? null;
        $period = $hours === null ? '' : $period;
        $filters = $tagged ? array_filter([
            'environment' => is_string($value = $request->query('environment')) ? $value : null,
            'release' => is_string($value = $request->query('release')) ? $value : null,
        ] + $this->tagFilter($request), fn ($value): bool => $value !== null && $value !== '') : [];

        $issues = Issue::query()
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $this->search($query, $search))
            ->when($hours !== null, fn ($query) => $query->where('last_seen_at', '>=', Carbon::now()->subHours((int) $hours)))
            ->tap(function (Builder $query) use ($filters): void {
                foreach ($filters as $key => $value) {
                    $query->whereExists(fn ($tags) => $tags->from('error_tags')
                        ->whereColumn('error_tags.issue_id', 'error_issues.id')
                        ->where('error_tags.key', $key)
                        ->where('error_tags.value', $value));
                }
            })
            ->orderByDesc($sort)
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $counts = Issue::query()->toBase()->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return response()->view('ruvelo-errors::index', [
            'issues' => $issues,
            'status' => $status,
            'search' => $search,
            'sort' => match ($sort) {
                'occurrences' => 'count',
                'users' => 'users',
                default => 'last',
            },
            'period' => $period,
            'periods' => self::PERIODS,
            'filters' => $filters,
            'options' => $tagged ? ['environment' => $this->values('environment'), 'release' => $this->values('release')] : [],
            'tagged' => $tagged,
            'counts' => $counts->map(fn ($count): int => (int) $count)->all(),
            'trends' => $this->trends($issues->getCollection()->modelKeys()),
            'dropped' => $errors->dropped(),
        ]);
    }

    /**
     * ?tag=browser:Safari 18, from a breakdown on an error's page.
     *
     * @return array<string, string>
     */
    private function tagFilter(Request $request): array
    {
        $tag = $request->query('tag');

        if (! is_string($tag) || ! str_contains($tag, ':')) {
            return [];
        }

        [$key, $value] = explode(':', $tag, 2);

        return $key === '' || in_array($key, ['environment', 'release'], true) ? [] : [mb_substr($key, 0, 32) => $value];
    }

    /**
     * A tag's values across all errors, most recently seen first: the
     * choices of a filter.
     *
     * @return list<string>
     */
    private function values(string $key): array
    {
        return array_values((new Issue)->getConnection()->table('error_tags')
            ->where('key', $key)
            ->groupBy('value')
            ->orderByRaw('max(last_seen_at) desc')
            ->limit(20)
            ->pluck('value')
            ->map(fn ($value): string => (string) $value)
            ->all());
    }

    /** Whether the 1.2 migration has run. */
    private function hasTags(): bool
    {
        try {
            return (new Issue)->getConnection()->getSchemaBuilder()->hasTable('error_tags');
        } catch (\Throwable) {
            return false;
        }
    }

    public function show(Request $request, string $issue): Response
    {
        $issue = $this->issue($issue);
        $occurrences = $issue->occurrenceRecords()->orderByDesc('id')->get();

        $selected = $request->filled('occurrence')
            ? $occurrences->firstWhere('id', (int) $request->query('occurrence'))
            : null;

        return response()->view('ruvelo-errors::show', [
            'issue' => $issue,
            'breakdown' => $this->hasTags() ? $issue->breakdown() : [],
            'occurrences' => $occurrences,
            'occurrence' => $selected ?? $occurrences->first(),
            'trend' => $issue->daily(30),
        ]);
    }

    public function status(Request $request, string $issue, Errors $errors): RedirectResponse
    {
        $issue = $this->issue($issue);
        $status = $request->input('status');

        abort_unless(is_string($status) && in_array($status, Issue::STATUSES, true), 422);

        $errors->status($issue, $status);

        return redirect()->route('errors.show', $issue)->with('ruvelo-errors.status', match ($status) {
            Issue::RESOLVED => 'Resolved. If it happens again, it reopens.',
            Issue::IGNORED => 'Ignored. It’s still counted, but never notifies.',
            default => 'Reopened.',
        });
    }

    /** By id, so the pages don't depend on the web group's route bindings. */
    private function issue(string $id): Issue
    {
        return Issue::query()->findOrFail((int) $id);
    }

    /**
     * The words as typed: % and _ aren't wildcards. SQLite and SQL Server
     * have no escape character unless told, and SQL Server reads [ too.
     *
     * @param  Builder<Issue>  $query
     */
    private function search(Builder $query, string $search): void
    {
        $driver = $query->getModel()->getConnection()->getDriverName();
        $special = $driver === 'sqlsrv' ? '%_[\\' : '%_\\';
        $like = '%'.addcslashes($search, $special).'%';

        $query->where(function (Builder $query) use ($driver, $like): void {
            if (! in_array($driver, ['sqlite', 'sqlsrv'], true)) {
                $query->whereLike('exception', $like)->orWhereLike('message', $like)->orWhereLike('file', $like);

                return;
            }

            // file is a keyword in SQL Server; bracketed there, quoted here.
            $file = $driver === 'sqlsrv' ? "lower([file]) like lower(?) escape '\\'" : "lower(\"file\") like lower(?) escape '\\'";

            $query->whereRaw("lower(exception) like lower(?) escape '\\'", [$like])
                ->orWhereRaw("lower(message) like lower(?) escape '\\'", [$like])
                ->orWhereRaw($file, [$like]);
        });
    }

    /**
     * Occurrences a day for each issue on the page, in one query.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, list<int>> Issue id => counts, oldest day first
     */
    private function trends(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $from = Carbon::today()->subDays(self::DAYS - 1);
        $days = [];

        for ($day = $from->copy(); $day->lte(Carbon::today()); $day->addDay()) {
            $days[$day->toDateString()] = 0;
        }

        $trends = array_fill_keys(array_map('intval', $ids), $days);

        $rows = (new Issue)->getConnection()->table('error_counts')
            ->whereIn('issue_id', $ids)
            ->where('day', '>=', $from->toDateString())
            ->get(['issue_id', 'day', 'count']);

        foreach ($rows as $row) {
            $day = substr((string) $row->day, 0, 10);

            if (isset($trends[(int) $row->issue_id][$day])) {
                $trends[(int) $row->issue_id][$day] = (int) $row->count;
            }
        }

        return array_map(fn (array $series): array => array_values($series), $trends);
    }
}
