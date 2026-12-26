# Contributing to Laravel Errors

Thanks for helping! Bug reports, docs fixes and features are all welcome.

## Before you start

- **An error recorded wrong, or grouped wrong:** [open an issue](https://github.com/Ruvelo/laravel-errors/issues/new) with the exception, where it was thrown, what you expected, and your Laravel version. Leave out anything private from the trace.
- **Features:** open an issue first if it's more than a small change, so we can agree on the shape before you spend time on it.
- **Security issues:** don't open an issue. See [SECURITY.md](https://github.com/Ruvelo/.github/blob/main/SECURITY.md).

## Setup

You need PHP 8.3+, the `pdo_sqlite` extension and Composer.

```bash
git clone https://github.com/<you>/laravel-errors && cd laravel-errors
composer install
composer check
```

`composer check` runs exactly what CI runs:

| Command | What it does |
|---|---|
| `composer test` | PHPUnit, through Orchestra Testbench |
| `composer lint` | Code style check (Laravel Pint) |
| `composer format` | Fix code style |
| `composer analyse` | Static analysis (PHPStan level 8 with Larastan) |

## Making a change

1. Branch from `main`.
2. Write a test that fails without your change, in `tests/Feature` (recording, grouping, pages, API, commands) or `tests/Unit`.
3. Recording must stay cheap and must never throw: no queries in the request beyond the writes, nothing that can fail without a `catch`.
4. Run `composer format` and `composer check`.
5. Add a line under **Unreleased** in [CHANGELOG.md](CHANGELOG.md).
6. Open the pull request.

## Where things live

| Path | What |
|---|---|
| `src/Capture/Recorder.php` | Turns a reported exception into a report, and decides when to write it |
| `src/Capture/Fingerprint.php`, `StackTrace.php` | Which errors are the same; frames and code |
| `src/Capture/Redactor.php` | What counts as a secret |
| `src/Writer.php`, `src/Notifier.php` | Writing, the rate limit, regressions, notifications |
| `src/Http/`, `resources/views/` | The pages and the JSON feed |
| `lang/en/dashboard.php` | Every string of the pages |
| `src/Events/` | The events apps can listen for |
| `src/Console/` | The commands |
