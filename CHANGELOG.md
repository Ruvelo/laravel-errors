# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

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

[Unreleased]: https://github.com/Ruvelo/laravel-errors/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/Ruvelo/laravel-errors/releases/tag/v1.0.0
