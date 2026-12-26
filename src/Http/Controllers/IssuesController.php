<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Schema;
use Ruvelo\Errors\Workflow;

final class IssuesController extends Controller
{
    private const DAYS = 14;

    /** The list's "seen in the last…" choices, in hours. */
    private const PERIODS = ['24h' => 24, '7d' => 168, '30d' => 720];

    /** Snoozing: for a while, in hours, or for a number of occurrences. */
    private const SNOOZE_HOURS = ['1h' => 1, '24h' => 24, '7d' => 168];

    private const SNOOZE_TIMES = ['10', '100', '1000'];

    public function index(Request $request, Errors $errors): Response
    {
        $workflow = Schema::has('error_issues', 'assigned_to');
        $status = (string) $request->query('status', Issue::OPEN);
        $status = in_array($status, [...Issue::STATUSES, 'all', ...($workflow ? ['snoozed'] : [])], true) ? $status : Issue::OPEN;
        $me = $request->user() === null ? null : Workflow::who($request->user())[0];
        $mine = $workflow && $me !== null && $request->query('assigned') === 'me';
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
            ->when($status === 'snoozed', fn ($query) => $this->snoozed($query))
            // Spelled out: NOT (… > now) is NULL, not true, for errors never snoozed.
            ->when($status === Issue::OPEN && $workflow, fn ($query) => $query
                ->where(fn ($query) => $query->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', Carbon::now()))
                ->where(fn ($query) => $query->whereNull('snooze_left')->orWhere('snooze_left', 0)))
            ->when(! in_array($status, ['all', 'snoozed'], true), fn ($query) => $query->where('status', $status))
            ->when($mine, fn ($query) => $query->where('assigned_to', $me))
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

        $counts = Issue::query()->toBase()->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();

        if ($workflow) {
            $counts['snoozed'] = $this->snoozed(Issue::query())->count();
            $counts[Issue::OPEN] = max(0, ($counts[Issue::OPEN] ?? 0) - $counts['snoozed']);
        }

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
            'counts' => $counts,
            'workflow' => $workflow,
            'me' => $me,
            'mine' => $mine,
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
        return Schema::has('error_tags');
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
            'workflow' => Schema::has('error_issues', 'assigned_to'),
            'feedback' => Schema::has('error_feedback') ? $issue->feedback()->limit(50)->get() : collect(),
            'activity' => Schema::has('error_activity') ? $issue->activity()->orderByDesc('id')->limit(100)->get()->reverse()->values() : collect(),
            'me' => $request->user() === null ? null : Workflow::who($request->user())[0],
            'release' => app(Recorder::class)->release(),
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

        $next = $status === Issue::RESOLVED && $request->boolean('next');
        $next ? $errors->resolveInNextRelease($issue, $request->user()) : $errors->status($issue, $status, $request->user());

        return $this->back($issue, match (true) {
            $next => $this->done('resolved_next'),
            $status === Issue::RESOLVED => $this->done('resolved'),
            $status === Issue::IGNORED => $this->done('ignored'),
            default => $this->done('reopened'),
        });
    }

    public function assign(Request $request, string $issue, Errors $errors): RedirectResponse
    {
        $issue = $this->issue($issue);
        $user = $request->user();

        abort_if($user === null && $request->input('to') !== 'nobody', 422);

        $errors->assign($issue, $request->input('to') === 'nobody' ? null : $user, $user);

        return $this->back($issue, $issue->assigned_to === null ? $this->done('unassigned') : $this->done('assigned'));
    }

    public function snooze(Request $request, string $issue, Errors $errors): RedirectResponse
    {
        $issue = $this->issue($issue);
        $for = (string) $request->input('for');

        [$until, $times] = match (true) {
            isset(self::SNOOZE_HOURS[$for]) => [Carbon::now()->addHours(self::SNOOZE_HOURS[$for]), null],
            in_array($for, self::SNOOZE_TIMES, true) => [null, (int) $for],
            default => abort(422),
        };

        $errors->snooze($issue, $until, $times, $request->user());

        return $this->back($issue, $this->done('snoozed', ['when' => $issue->snoozeText()]));
    }

    public function comment(Request $request, string $issue, Errors $errors): RedirectResponse
    {
        $issue = $this->issue($issue);
        $body = $request->input('body');

        abort_unless(is_string($body) && trim($body) !== '', 422);

        $errors->comment($issue, $body, $request->user());

        return redirect()->to(route('errors.show', $issue).'#activity');
    }

    public function merge(Request $request, string $issue, Errors $errors): RedirectResponse
    {
        $issue = $this->issue($issue);
        $into = Issue::query()->find((int) $request->input('into'));

        if (! $into instanceof Issue || $into->is($issue)) {
            return $this->back($issue, $this->done('no_such_error', ['id' => (int) $request->input('into')]));
        }

        $errors->merge($into, $issue);

        return $this->back($into, $this->done('merged', ['id' => $issue->id]));
    }

    /** The list's checkboxes: resolve, ignore or merge the errors ticked. */
    public function bulk(Request $request, Errors $errors): RedirectResponse
    {
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('ids', []))));
        $issues = Issue::query()->whereKey(array_slice($ids, 0, 200))->orderByDesc('occurrences')->get();
        $action = (string) $request->input('action');

        abort_if($issues->isEmpty() || ! in_array($action, ['resolve', 'ignore', 'merge'], true), 422);

        if ($action === 'merge') {
            $into = $issues->shift();
            abort_unless($into instanceof Issue, 422);
            $errors->merge($into, ...$issues->all());

            return $this->back($into, $this->done('merged_many', count: $issues->count()));
        }

        foreach ($issues as $issue) {
            $errors->status($issue, $action === 'resolve' ? Issue::RESOLVED : Issue::IGNORED, $request->user());
        }

        return redirect()->back(fallback: route('errors.index'))->with('ruvelo-errors.status', $this->done($action === 'resolve' ? 'resolved_many' : 'ignored_many', count: $issues->count()));
    }

    private function back(Issue $issue, string $message): RedirectResponse
    {
        return redirect()->route('errors.show', $issue)->with('ruvelo-errors.status', $message);
    }

    /**
     * What an action did, in the app's language.
     *
     * @param  array<string, mixed>  $replace
     */
    private function done(string $key, array $replace = [], ?int $count = null): string
    {
        $key = 'ruvelo-errors::dashboard.done.'.$key;

        return (string) ($count === null ? __($key, $replace) : trans_choice($key, $count, $replace));
    }

    /**
     * Open, but quiet for now.
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    private function snoozed(Builder $query): Builder
    {
        return $query->where('status', Issue::OPEN)->where(fn ($query) => $query->where('snoozed_until', '>', Carbon::now())->orWhere('snooze_left', '>', 0));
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
