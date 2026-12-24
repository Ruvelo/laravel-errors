<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Controllers;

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

    public function index(Request $request, Errors $errors): Response
    {
        $status = (string) $request->query('status', Issue::OPEN);
        $status = in_array($status, [...Issue::STATUSES, 'all'], true) ? $status : Issue::OPEN;
        $search = trim((string) $request->query('q', ''));
        $sort = $request->query('sort') === 'count' ? 'occurrences' : 'last_seen_at';

        $issues = Issue::query()
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn ($query) => $query->where('exception', 'like', $like)->orWhere('message', 'like', $like)->orWhere('file', 'like', $like));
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
            'sort' => $sort === 'occurrences' ? 'count' : 'last',
            'counts' => $counts->map(fn ($count): int => (int) $count)->all(),
            'trends' => $this->trends($issues->getCollection()->modelKeys()),
            'dropped' => $errors->dropped(),
        ]);
    }

    public function show(Request $request, Issue $issue): Response
    {
        $occurrences = $issue->occurrenceRecords()->orderByDesc('id')->get();

        $selected = $request->filled('occurrence')
            ? $occurrences->firstWhere('id', (int) $request->query('occurrence'))
            : null;

        return response()->view('ruvelo-errors::show', [
            'issue' => $issue,
            'occurrences' => $occurrences,
            'occurrence' => $selected ?? $occurrences->first(),
            'trend' => $issue->daily(30),
        ]);
    }

    public function status(Request $request, Issue $issue, Errors $errors): RedirectResponse
    {
        $status = $request->input('status');

        abort_unless(is_string($status) && in_array($status, Issue::STATUSES, true), 422);

        $errors->status($issue, $status);

        return redirect()->route('errors.show', $issue)->with('ruvelo-errors.status', match ($status) {
            Issue::RESOLVED => 'Resolved. If it happens again, it reopens.',
            Issue::IGNORED => 'Ignored. It’s still counted, but never notifies.',
            default => 'Reopened.',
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
