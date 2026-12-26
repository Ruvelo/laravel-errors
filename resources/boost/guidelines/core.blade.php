## ruvelo/laravel-errors

Error tracking stored in the app's database. Every exception Laravel reports is recorded and grouped; nothing to call for that. Don't add Sentry-style `captureException` calls: `report($e)` is enough.

@verbatim
<code-snippet name="Errors" lang="php">
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Contracts\Fingerprinted;

report($e);                                  // a caught exception you still want recorded
Errors::notifyUsing(fn ($issue, string $kind) => User::where('is_admin', true)->get());
Gate::define('viewErrors', fn (User $user) => $user->is_admin);   // pages at /errors

class PaymentFailed extends RuntimeException implements Fingerprinted
{
    public function fingerprint(): ?string { return 'payment:'.$this->gateway; }   // group these together
}
</code-snippet>
@endverbatim

- Commands: `errors:list`, `errors:show {id}` (`--json` for the trace, request and causes), `errors:resolve {id}` (`--next`: in the next release), `errors:ignore {id}`, `errors:reopen {id}`, `errors:merge {into} {others*}`, `errors:summary`, `errors:test`, `errors:doctor` (checks the setup).
- Workflow from code: `Errors::resolveInNextRelease($issue)`, `Errors::snooze($issue, until: now()->addDay())` or `times: 100`, `Errors::assign($issue, $user)`, `Errors::comment($issue, '...', by: $user)`, `Errors::merge($into, $other)`.
- Alerts: `ERRORS_SLACK_WEBHOOK`, `ERRORS_DISCORD_WEBHOOK`, `ERRORS_WEBHOOK_URL` (+ `ERRORS_WEBHOOK_SECRET`), rules in `config('errors.alerts')` (`['occurrences' => 100, 'per' => 'hour']`, `['spike' => 5]`, `['users' => 50]`), `ERRORS_WEEKLY_SUMMARY=true`.
- Opt-in extras: `ERRORS_CRONS=true` watches scheduled tasks (missed, failing, stuck; page at `/errors/crons`); `ERRORS_BROWSER=true` plus `@errorsBrowser` in the layout's `<head>` records JavaScript errors; `ERRORS_FEEDBACK=true` adds a feedback form to the 500 page (or `@errorsFeedback` in a custom one; `Errors::lastEventToken()` for a hand-made form).
- In tests: `Errors::assertRecorded(PaymentFailed::class)`, `Errors::assertNotRecorded(...)`, `Errors::assertNothingRecorded()`.
- Put request-wide values in Laravel's `Context` (tenant, order id): they're saved with each error. Keys named like secrets are blanked. Keys listed in `config('errors.tags')` also become filterable tags.
- Breadcrumbs (queries, logs, HTTP calls, jobs, mail) are kept automatically; add one with `Errors::breadcrumb('payment', 'Charging the card')`.
- `ERRORS_LOG_LEVEL=error` records `Log::error()` messages without an exception as errors; `errors.request.body` keeps redacted request bodies (off by default).
- Models: `Ruvelo\Errors\Models\Issue` (status open, resolved or ignored), `Occurrence`, `Monitor` (scheduled tasks) and `Feedback`. Events: `IssueCreated`, `IssueRegressed`, `IssueWoke`, `IssueResolved`, `IssueIgnored`, `IssueReopened`, `IssueAssigned`, `IssueSnoozed`, `MonitorMissed`, `MonitorFailed`, `MonitorStuck`, `MonitorRecovered`.
- `ERRORS_NOTIFY_MAIL` for email alerts; `ERRORS_ENABLED=false` turns recording off.
