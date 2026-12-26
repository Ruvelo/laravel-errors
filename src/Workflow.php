<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Capture\Text;
use Ruvelo\Errors\Events\IssueAssigned;
use Ruvelo\Errors\Events\IssueIgnored;
use Ruvelo\Errors\Events\IssueReopened;
use Ruvelo\Errors\Events\IssueResolved;
use Ruvelo\Errors\Events\IssueSnoozed;
use Ruvelo\Errors\Models\Activity;
use Ruvelo\Errors\Models\Issue;

/**
 * Working on errors: status, assignee, snooze, comments and merging, each
 * kept in the error's activity. What needs the 1.3 migration does nothing
 * until it has run.
 *
 * @internal Use the Errors facade.
 */
final class Workflow
{
    /**
     * @param  'open'|'resolved'|'ignored'|string  $status
     */
    public function status(Issue $issue, string $status, ?object $by = null, bool $inNextRelease = false): Issue
    {
        if (! in_array($status, Issue::STATUSES, true)) {
            throw new InvalidArgumentException("Unknown error status [{$status}].");
        }

        $release = $status === Issue::RESOLVED && $inNextRelease ? app(Recorder::class)->release() : null;

        $issue->forceFill([
            'status' => $status,
            'resolved_at' => $status === Issue::RESOLVED ? Carbon::now() : null,
            'regressed_at' => $status === Issue::OPEN ? $issue->regressed_at : null,
            // Coming back after being resolved is news, even within the cooldown.
            'notified_at' => $status === Issue::RESOLVED ? null : $issue->notified_at,
        ]);

        if ($this->workflow()) {
            $issue->forceFill(['resolved_release' => $release, 'snoozed_until' => null, 'snooze_left' => null]);
        }

        $issue->save();

        $this->log($issue, match ($status) {
            Issue::RESOLVED => 'resolved',
            Issue::IGNORED => 'ignored',
            default => 'reopened',
        }, $by, $release);

        event(match ($status) {
            Issue::RESOLVED => new IssueResolved($issue, $by, $release),
            Issue::IGNORED => new IssueIgnored($issue, $by),
            default => new IssueReopened($issue, $by),
        });

        return $issue;
    }

    /** To someone in the app, or to no one with null. */
    public function assign(Issue $issue, ?object $user, ?object $by = null): Issue
    {
        if (! $this->workflow()) {
            return $issue;
        }

        [$id, $name] = $user === null ? [null, null] : self::who($user);

        $issue->forceFill(['assigned_to' => $id, 'assigned_name' => $name])->save();
        $this->log($issue, $user === null ? 'unassigned' : 'assigned', $by ?? $user, $name);
        event(new IssueAssigned($issue, $user, $by));

        return $issue;
    }

    /**
     * Quiet until a moment, or until it happens $times more times, then
     * open again with a notification. Snoozing a resolved or ignored
     * error opens it.
     */
    public function snooze(Issue $issue, ?Carbon $until = null, ?int $times = null, ?object $by = null): Issue
    {
        if (! $this->workflow()) {
            return $issue;
        }

        if ($until === null && ($times === null || $times < 1)) {
            throw new InvalidArgumentException('Snooze until a moment, or for a number of occurrences.');
        }

        $issue->forceFill([
            'status' => Issue::OPEN,
            'resolved_at' => null,
            'resolved_release' => null,
            'snoozed_until' => $until,
            'snooze_left' => $times !== null && $times > 0 ? $times : null,
            // Waking up is news.
            'notified_at' => null,
        ])->save();

        $this->log($issue, 'snoozed', $by, $issue->snoozeText());
        event(new IssueSnoozed($issue, $by));

        return $issue;
    }

    public function comment(Issue $issue, string $body, ?object $by = null): ?Activity
    {
        $body = trim(Text::clean($body, 5000));

        return $body === '' ? null : $this->log($issue, 'comment', $by, $body);
    }

    /**
     * Moves other errors into this one: their occurrences, counts, tags and
     * activity. They're deleted, and what would have been them is counted
     * here from now on.
     */
    public function merge(Issue $into, Issue ...$others): Issue
    {
        $others = array_values(array_filter($others, fn (Issue $other): bool => $other->id !== $into->id));

        if ($others === []) {
            return $into;
        }

        $db = $into->getConnection();

        $db->transaction(function () use ($db, $into, $others): void {
            foreach ($others as $other) {
                $db->table('error_occurrences')->where('issue_id', $other->id)->update(['issue_id' => $into->id]);
                $this->mergeCounts($db, 'error_counts', ['day'], $into->id, $other->id);

                if (Schema::has('error_tags')) {
                    $this->mergeCounts($db, 'error_tags', ['key', 'value'], $into->id, $other->id);
                }

                if (Schema::has('error_activity')) {
                    $db->table('error_activity')->where('issue_id', $other->id)->update(['issue_id' => $into->id]);
                }

                if (Schema::has('error_aliases')) {
                    $db->table('error_aliases')->where('issue_id', $other->id)->update(['issue_id' => $into->id]);
                    $db->table('error_aliases')->insert(['fingerprint' => $other->fingerprint, 'issue_id' => $into->id]);
                }

                $into->forceFill([
                    'occurrences' => $into->occurrences + $other->occurrences,
                    'first_seen_at' => min($into->first_seen_at, $other->first_seen_at),
                    'last_seen_at' => max($into->last_seen_at, $other->last_seen_at),
                ]);

                if (Schema::has('error_issues', 'users')) {
                    $users = (int) $db->table('error_tags')->where('issue_id', $into->id)->where('key', 'user')->count();
                    $into->forceFill(['users' => max($users, (int) $into->users)]);
                }

                $into->save();
                $other->delete();

                $this->log($into, 'merged', null, $other->shortException().': '.mb_strimwidth($other->message, 0, 80, '…'));
            }
        });

        return $into->refresh();
    }

    /**
     * Adds an error's counted rows to another's, row by row.
     *
     * @param  list<string>  $keys  What a row is counted by, beside the error
     */
    private function mergeCounts(ConnectionInterface $db, string $table, array $keys, int $into, int $from): void
    {
        foreach ($db->table($table)->where('issue_id', $from)->get() as $row) {
            $where = ['issue_id' => $into];

            foreach ($keys as $key) {
                $where[$key] = $row->{$key};
            }

            $updated = $db->table($table)->where($where)->increment('count', (int) $row->count);

            if ($updated === 0) {
                $db->table($table)->insert(['count' => (int) $row->count] + $where + array_diff_key((array) $row, $where + ['issue_id' => 0, 'count' => 0]));
            }
        }

        $db->table($table)->where('issue_id', $from)->delete();
    }

    /** Keeps what happened, when the 1.3 migration has run. */
    public function log(Issue $issue, string $type, ?object $by = null, ?string $body = null): ?Activity
    {
        if (! Schema::has('error_activity')) {
            return null;
        }

        [$id, $name] = $by === null ? [null, null] : self::who($by);

        return Activity::query()->create([
            'issue_id' => $issue->id,
            'type' => $type,
            'user_id' => $id,
            'user_name' => $name,
            'body' => $body === null ? null : Text::clean($body, 5000),
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * An app user's id and the name to show: name, email, or the id.
     *
     * @return array{string|null, string}
     */
    public static function who(object $user): array
    {
        $id = $user instanceof Authenticatable ? $user->getAuthIdentifier() : ($user->id ?? null);
        $id = is_scalar($id) ? mb_substr((string) $id, 0, 64) : null;

        foreach (['name', 'email'] as $field) {
            $value = $user->{$field} ?? null;

            if (is_string($value) && trim($value) !== '') {
                return [$id, Text::clean(trim($value), 120)];
            }
        }

        return [$id, $id === null ? 'Someone' : 'User '.$id];
    }

    private function workflow(): bool
    {
        return Schema::has('error_issues', 'assigned_to');
    }
}
