# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.7.0] - 2026-12-31

### Changed

- **An error page that says what went wrong**, as in Ruvelo Errors for WordPress: the message is the headline, with the exception and the function of your app at fault above it; a line says what Resolved, Ignored or Back again means; each occurrence starts with its request (or command) and user; the numbers and dates are larger; a trend with nothing in it says so.
- Buttons are pills, like the tabs, matching Ruvelo Errors for WordPress. A site that sets `--ruvelo-radius` keeps its own; `--ruvelo-button-radius` sets the buttons alone.

### Fixed

- Since 1.6.0, a few classes were missing their `errors-` prefix, so the line that failed was no longer highlighted in the stack trace, the trace's frames and the Resolve button lost their styles, and comments lost their dot in the activity. A test now checks every class on the pages.

## [1.6.0] - 2026-12-28

### Added

- The pages can sit inside your own layout, in your colours, with no views to publish: `ERRORS_LAYOUT` and `ERRORS_SECTION` (or the shared `RUVELO_LAYOUT` and `RUVELO_SECTION`) name your layout and its section, and the `--ruvelo-*` CSS variables carry your colours, font and radius. A layout that fails to render falls back to the pages' own. The feedback form takes the same colours. Without them nothing changes.

### Changed

- The pages' CSS classes start with `errors-` (`errors-row`, `errors-badge`…), so your own styles for common names like `.wrap`, `.brand` or `.status` don't reach them inside your layout. Views you published keep working: they carry their own copy of the styles.

## [1.5.0] - 2026-12-26

Nothing to migrate, nothing changes until you use it.

### Added

- **Events** for working on errors and for cron monitors: `IssueResolved`, `IssueIgnored`, `IssueReopened`, `IssueAssigned`, `IssueSnoozed`, `IssueWoke`, `MonitorMissed`, `MonitorFailed`, `MonitorStuck` and `MonitorRecovered`, beside `IssueCreated` and `IssueRegressed`.
- **Queued notifications**, opt-in: `notifications.queue` (`ERRORS_NOTIFY_QUEUE`) set to `true` or a queue's name sends mail and users' notifications from a queue worker. Null, the default, sends them at once as before.
- **Translations**: every string of the pages, their notices and the activity log goes through `ruvelo-errors::dashboard`; `php artisan vendor:publish --tag=errors-lang` to translate them. English is unchanged.

### Fixed

- With a Content Security Policy, the pages' inline `<style>` now carries `Vite::cspNonce()` like their script did, and the trend bars, breakdown bars and filter selects no longer use inline `style` and `onchange` attributes, which a nonce can't allow. The feedback page's styles moved into a nonced `<style>` too. Without a nonce, the pages look and work the same.

## [1.4.0] - 2026-12-25

Run `php artisan migrate`: one migration (an `error_monitors` and an `error_feedback` table). Everything new is off until you turn it on.

### Added

- **Cron monitors** (`ERRORS_CRONS`): every scheduled task's runs, outcome and length at `/errors/crons`, with the scheduler's last run. Alerts when a task is missed, fails twice in a row or is stuck, and when it's fine again, through the usual channels (`cron.*` webhooks). `errors:doctor` says when the scheduler last ran.
- **Browser errors** (`ERRORS_BROWSER`): `@errorsBrowser` adds a 1 KB inline script that sends uncaught JavaScript errors and unhandled rejections, with their stack traces, to the same list, marked *Browser*. Grouped across builds; same-site only, rate-limited, sampled if you like; extensions, bots and cross-origin noise left out.
- **Feedback** (`ERRORS_FEEDBACK`): a form on the 500 page (or `@errorsFeedback` in yours) asks what the person was doing; it shows on the error and is sent on once an hour per error. `Errors::lastEventToken()` for a form of your own.

## [1.3.0] - 2026-12-25

Run `php artisan migrate`: one migration (five columns on errors, an `error_activity` and an `error_aliases` table). Until it has run, everything works as in 1.2.

### Added

- **Resolve in next release**: occurrences on the release running now are counted but don't reopen the error; one on a later release does. `Errors::resolveInNextRelease()`, `errors:resolve --next`.
- **Snooze** for an hour, a day, a week, or until 10, 100 or 1,000 more occurrences; a Snoozed tab; a notification when it wakes. `Errors::snooze()`.
- **Assign** to yourself, *assigned to me* on the list. `Errors::assign()`.
- **Comments and activity**: what was said and done about an error, by whom. `Errors::comment()`.
- **Merge** errors, from an error's page, by ticking them in the list, or `errors:merge`: occurrences, counts, tags and activity move, and errors like the merged ones are counted in the one kept.
- **Bulk actions** on the list: resolve, ignore or merge the errors ticked.
- **Slack, Discord and webhooks**: `ERRORS_SLACK_WEBHOOK`, `ERRORS_DISCORD_WEBHOOK`, `ERRORS_WEBHOOK_URL` with `ERRORS_WEBHOOK_SECRET` (HMAC-signed JSON). Messages can't format the post or mention anyone.
- **Alert rules**, opt-in (`errors.alerts`): occurrences per hour or day, spikes against the last 7 days, people hit, per environment. Once per error per window.
- **Weekly summary**, opt-in (`ERRORS_WEEKLY_SUMMARY`): Monday at 8:00; `errors:summary` any time.
- The feed has `snoozed` and `assigned`; `errors:show` shows them.

### Changed

- `Errors::resolve()`, `ignore()`, `reopen()` and `status()` take who did it (`by:`), for the activity.

## [1.2.1] - 2026-12-24

### Fixed

- Every listener the package registers is guarded: a failure in one (a job whose payload can't be read, say) never reaches the app's own query, job, command or log call.
- A breadcrumb, tag or request body that can't be read no longer costs the error: it's recorded without it.
- If counting an error's tags fails, its occurrence is still stored and its alert still sent.

### Changed

- Breadcrumbs cost less: one is only cut to size when added (about 2.5 µs a query), and cleaned and redacted when an error keeps it.
- User agents are read up to 512 characters.

## [1.2.0] - 2026-12-24

Run `php artisan migrate`: one migration (two columns on occurrences, one on errors, and an `error_tags` table). Until it has run, errors are recorded as before.

### Added

- **Breadcrumbs**: the route, queries (SQL only), log messages, HTTP calls, queued jobs and mail before an error, with their timing; reset per request, job and command; redacted; `Errors::breadcrumb()` for your own. `ERRORS_BREADCRUMBS`, and per source in `errors.breadcrumbs`.
- **Breakdowns**: occurrences are tagged with release, environment, URL, browser, system, device and user, and an error's page shows how they split. Your own tags from `Context` keys named in `errors.tags`.
- **People hit**: a count per error, on its page, in the list (sort by it), the feed and `errors:show`.
- **Filters** on the list: last seen within 24 hours, 7 or 30 days, environment, release, and any tag.
- **Log messages as errors**, opt-in: `ERRORS_LOG_LEVEL=error` records `Log::error()` calls with no exception, grouped by wording.
- **Request bodies**, opt-in: `errors.request.body` keeps a failed request's form or JSON fields, redacted, files by name, keys only past 4 KB.
- Job sources say the connection, queue and attempt: `job App\Jobs\SendInvoice (redis/emails, attempt 2)`.
- Copy as Markdown includes the browser, the system and the last breadcrumbs.
- With [Laravel Device](https://github.com/Ruvelo/laravel-device) installed, it reads browsers and devices; otherwise a few rules do.

## [1.1.0] - 2026-12-24

Run `php artisan migrate`: two small migrations (a column and, on PostgreSQL and SQLite, an index).

### Added

- **Caused by**: each occurrence keeps the exceptions it wraps, up to five, with their message and where the app was.
- **Links**: frames open in your editor (`ERRORS_EDITOR`, or Laravel's `app.editor`; `ERRORS_EDITOR_PATH`) and in your repository at the occurrence's release (`ERRORS_REPOSITORY` for GitHub, GitLab or Bitbucket, or an `ERRORS_SOURCE_URL` template).
- **Copy as Markdown** on an error's page, and **Create issue** with a repository set.
- `errors:doctor`: checks recording, the database and its migrations, the cache, the release, the mailer and who can see the pages.
- Assertions for an app's tests: `Errors::assertRecorded()`, `assertNotRecorded()`, `assertNothingRecorded()`.
- `errors:show --json`; `errors.prune.schedule` to run `errors:prune` yourself.
- A [live demo](https://ruvelo.github.io/laravel-errors/), built from the package in CI.

### Changed

- A resolved error that comes back notifies even within the cooldown: someone said it was fixed.
- Without a token, the JSON feed needs your own middleware **and** the `viewErrors` gate (403 otherwise), as the pages do.
- An ignored error is counted, but its occurrences are no longer stored.
- `hash` and `jwt` are among the redacted words; words of five letters or more match inside keys (`accesstoken`).

### Fixed

- A query error no longer stores the values bound to it (Laravel writes them into its message): it keeps the database's message, with the values it repeats blanked, and the SQL with its placeholders. Query errors that differ only by value are one error.
- Route parameters named like secrets (`/reset-password/{token}`) are blanked in the URL's path.
- PHP 8.4 closure names are relative to the app, so an error in a routes file is the same error across deploys to new directories.
- A middleware that only passes the request on is no longer where a framework error is grouped.
- Anonymous exception classes are stored; very long messages are cut before they're cleaned.
- A web request is the source of its errors, and a failed job or task stops being the source after its own error.
- Under Octane, errors are recorded in the request's sandbox and written when each request ends.
- Out-of-memory errors get room to be recorded; a failure while recording is logged.
- Search takes `%` and `_` as typed on SQLite and SQL Server too.
- The pages find errors by id, so they work without the `web` group's route bindings, and send `X-Frame-Options: DENY`, `nosniff` and `Cache-Control: no-store`.
- Mails show an error's message as written, not as Markdown; the console shows it as written, not as console tags.
- `errors:import` works on a table without an `id`, finds what it imported before, and cleans what it brings in.

## [1.0.0] - 2026-12-24

First release.

### Added

- Records every exception Laravel reports, with nothing to add to `bootstrap/app.php`: 404s, validation, auth, CSRF, rate limits, HTTP errors below 500, `dontReport` and an `ignore` list left out.
- Groups errors by exception class and the first frame of the app's own code (file and function, not line). View errors are grouped under the error inside them, at their Blade file; errors that never touch the app's code by their message, with numbers, ids and quoted values taken out. `Fingerprinted` exceptions and `Errors::fingerprintUsing()` can group their own way.
- Per error: count, daily counts, first and last seen, last release, status. The last 20 occurrences with the stack trace (the app's frames with their code), the request, the user's id, the command, job or scheduled task running, the release (git commit, read from `.git`), environment, PHP and Laravel versions, and Laravel's Context.
- Secrets blanked in query strings, headers, context and messages; no request bodies or cookies; IPs off by default.
- Writes after the response in web requests, once per error per request, at most `ERRORS_RATE_LIMIT` a minute (the rest counted as dropped), optionally on its own database connection. Recording never throws.
- Open, resolved and ignored errors; a resolved error that comes back reopens as a regression.
- Notifications for new and returning errors, by mail to `ERRORS_NOTIFY_MAIL` and to the app's users through `Errors::notifyUsing()`, with a cooldown per error. Ruvelo Inbox aware.
- Pages at `/errors` behind the `viewErrors` gate (local only by default): a searchable list with 14-day trends, and an error page with its trace, requests, context and the last 30 days.
- Commands: `errors:list`, `errors:show`, `errors:resolve`, `errors:ignore`, `errors:reopen`, `errors:test`, `errors:prune` (scheduled daily) and `errors:import` for an existing error table.
- An optional JSON feed at `/api/errors`, token-protected, with routes to resolve, ignore and reopen; the same data as `Errors::feed()`, `countSince()` and `recent()`.
- Events `IssueCreated` and `IssueRegressed`, and guidelines for Laravel Boost.

### Since 1.0.0-beta.1

- An error reported inside a database transaction is written once the transaction ends, so a rollback no longer takes it with it (and PostgreSQL no longer refuses it); at shutdown, a transaction still open is rolled back first. A test's own transaction doesn't hold errors back.
- Invalid UTF-8 and control characters are cleaned from everything stored, so errors carrying binary data are no longer lost on MySQL, PostgreSQL or in JSON.
- Context over 16 KB is kept as its keys only; long messages are trimmed before they're redacted.
- Frames are recognised as the app's own when the app's root is a symlink.
- Tested on MySQL, MariaDB and PostgreSQL as well as SQLite.

[Unreleased]: https://github.com/Ruvelo/laravel-errors/compare/v1.7.0...HEAD
[1.7.0]: https://github.com/Ruvelo/laravel-errors/compare/v1.6.0...v1.7.0
[1.6.0]: https://github.com/Ruvelo/laravel-errors/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/Ruvelo/laravel-errors/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/Ruvelo/laravel-errors/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/Ruvelo/laravel-errors/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/Ruvelo/laravel-errors/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/Ruvelo/laravel-errors/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/Ruvelo/laravel-errors/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/Ruvelo/laravel-errors/releases/tag/v1.0.0
