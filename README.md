<p align="center">
  <a href="#what-it-records"><strong>What it records</strong></a> &nbsp;&nbsp;&nbsp;
  <a href="#configuration"><strong>Configuration</strong></a> &nbsp;&nbsp;&nbsp;
  <a href="#for-developers"><strong>Developer guide</strong></a> &nbsp;&nbsp;&nbsp;
  <a href="CHANGELOG.md"><strong>Changelog</strong></a>
</p>

<p align="center">
  <a href="https://github.com/Ruvelo/laravel-errors/actions/workflows/tests.yml"><img src="https://github.com/Ruvelo/laravel-errors/actions/workflows/tests.yml/badge.svg" alt="Tests"></a>
  <img src="https://img.shields.io/badge/Laravel-12%20%7C%2013-3d4eff" alt="Laravel 12 | 13">
  <img src="https://img.shields.io/badge/PHP-8.3%2B-3d4eff" alt="PHP 8.3+">
  <img src="https://img.shields.io/badge/PHPStan-level%208-3d4eff" alt="PHPStan level 8">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-3d4eff" alt="MIT license"></a>
</p>

# Laravel Errors

**Error tracking inside your Laravel app.** Production errors, grouped by where they come from in your code, with the stack trace, the request and the release they happened on. Resolve one and you hear about it if it comes back. It all lives in your own database: no service to sign up for, no client keys, no JavaScript build, and nothing new in `bootstrap/app.php`.

```
composer require ruvelo/laravel-errors
php artisan migrate
echo "ERRORS_NOTIFY_MAIL=you@example.com" >> .env
php artisan errors:test
```

That's all: every exception Laravel reports is now recorded, and you get an email for each new error. Open `/errors` on your local machine to see them, and [let your admins in](#who-can-see-the-pages) in production.

## What it records

**One row per error**, however often it happens. Errors are grouped by the exception's class and the first place in **your** code it went through: the file and the function, not the line, so an edit above it doesn't make it a new error. Laravel's own frames don't count, so a broken view is grouped under its Blade file, not under the line of Laravel that rendered it. An error that never touches your code (a scheduled command that failed in its own process, a driver that can't connect) is grouped by its message, with numbers, ids and quoted values taken out.

**For each error:** how many times, a count per day, first and last seen, the last release, and whether it's open, resolved or ignored.

**The last 20 occurrences**, each with:

- the stack trace, your own frames picked out with a few lines of their code;
- the request: method, URL, route, a few safe headers;
- the signed-in user's id (only if already loaded: it never queries for one);
- what was running: `GET /checkout`, `artisan shop:sync`, `job App\Jobs\SendInvoice`, `schedule news:fetch`;
- the release (the git commit, read from `.git`), the environment, PHP and Laravel versions;
- whatever the app put in Laravel's [`Context`](https://laravel.com/docs/context).

**Never recorded:** request bodies, cookies, or headers other than a short safe list. Anything named like a password, token, secret, key, session or card is blanked wherever it appears: in the URL's query, the headers, the context, and in messages (`Bearer …`, `mysql://user:password@…`, `token=…`). IP addresses only if you turn them on.

**Not errors:** 404s, validation failures, authentication and authorisation, CSRF, rate limits and any HTTP error below 500, plus Laravel's own `dontReport` list and yours.

## Staying out of the way

- **After the response.** In a web request the error is written once the response has gone, so the visitor waits for nothing. A fatal error that ends PHP is still written, from the shutdown handler. In the console and in queue workers it's written at once, unless a database transaction is open: then it waits for that to end, so a rollback can't take the error with it (the transaction your tests wrap themselves in doesn't count).
- **Bounded.** Messages are cut at 2,000 characters, context that comes to more than 16 KB is kept as its keys only, and every string is made valid UTF-8, so an error with binary data in it is still recorded.
- **Once per request.** The same error ten times in one request or job is one write, counting ten.
- **Storm-proof.** At most 300 writes a minute across the app (`ERRORS_RATE_LIMIT`). Past that, errors are counted as dropped and the pages say so, so a bad deploy can't fill your database or slow it down.
- **Never makes it worse.** If recording fails, one line goes to your log and that's it: it never throws, never records its own failures, never loops. To keep recording when the main database is what's failing, give it its own connection (`ERRORS_DB_CONNECTION`), an SQLite file for instance.
- **Cleans up after itself.** `errors:prune` runs daily: occurrences after 30 days, and resolved or ignored errors not seen for 90.

## Resolving

Each error is **open**, **resolved** or **ignored**.

- **Resolve** it once it's fixed. If it happens again it reopens, marked *Back again*, and you're told.
- **Ignore** it to stop hearing about it. It's still counted, but its occurrences aren't kept.

From the pages, from the console (`php artisan errors:resolve 12`), from code (`Errors::resolve($issue)`), or from a dashboard through the [JSON feed](#a-dashboard-over-several-apps).

## Notifications

You're told about **new errors** and **errors that come back** after being resolved. Otherwise at most once per error an hour (`cooldown_minutes`); a resolved error that comes back is always news.

```
ERRORS_NOTIFY_MAIL=ops@example.com,you@example.com
```

To tell users of the app, on their own channels:

```php
use Ruvelo\Errors\Facades\Errors;

Errors::notifyUsing(fn ($issue, string $kind) => User::where('is_admin', true)->get());
```

They get it on `errors.notifications.channels`: `mail` by default, `database` too if you add it. With [Ruvelo Inbox](https://github.com/Ruvelo/laravel-inbox) installed and `database` among the channels, it shows in their inbox and bell and respects their preferences, with nothing else to set up. To do something else, listen for `IssueCreated` and `IssueRegressed`.

## Who can see the pages

The pages are at `/errors` and, as with Telescope and Horizon, only in the `local` environment until you say otherwise. Define the `viewErrors` gate, in a service provider's `boot()`:

```php
Gate::define('viewErrors', fn (User $user) => $user->is_admin);
```

The list filters by status, searches exceptions, messages and files, sorts by latest or most frequent, and shows each error's last 14 days. An error's page has its trace with your code expanded and the framework folded away, the request and context of each of its last occurrences, its last 30 days, and the Resolve, Ignore and Reopen buttons.

## The console

| Command | |
|---|---|
| `errors:list` | The open errors, latest first. `--status=resolved\|ignored\|all`, `--limit=`, `--json` |
| `errors:show 12` | An error and the trace of its latest occurrence. By id or fingerprint |
| `errors:resolve 12 14`, `errors:ignore 12`, `errors:reopen 12` | Change errors' status |
| `errors:test` | Reports a test error through Laravel and checks it was recorded |
| `errors:prune` | Deletes old occurrences and errors. Scheduled daily |
| `errors:import` | Brings in errors from a table of your own. [See below](#importing-errors-you-already-have) |

## A dashboard over several apps

Each app can serve its errors as JSON, for a dashboard that watches several, and take resolve, ignore and reopen from it. It's off until you turn it on:

```
ERRORS_API_ENABLED=true
ERRORS_API_TOKEN=a-long-random-string
```

```
GET  /api/errors                         Authorization: Bearer <token>
POST /api/errors/{fingerprint}/resolve   (or /ignore, /reopen)
```

```json
{
  "generated_at": "2026-12-24T10:00:00+00:00",
  "dropped": 0,
  "errors": [
    {
      "fingerprint": "9f2c…",
      "exception": "QueryException",
      "message": "SQLSTATE[23000]: Integrity constraint violation…",
      "where": "app/Http/Controllers/OrderController.php:48",
      "occurrences": 12,
      "first_seen": "2026-12-20T08:14:03+00:00",
      "last_seen": "2026-12-24T09:58:41+00:00",
      "status": "open",
      "regressed": false,
      "url": "https://shop.example/errors/31"
    }
  ]
}
```

`?status=open` and `?limit=` narrow it. Without a token, the routes stay closed (404) unless `errors.api.middleware` has middleware of your own to sign the caller in, such as `auth:sanctum`, and then the `viewErrors` gate decides, as for the pages.

The same data is available in PHP: `Errors::feed()`, and for a summary, `Errors::countSince($since)` and `Errors::recent($since)`.

## Importing errors you already have

If your app already writes errors to a table (one row per error, with `fingerprint`, `exception`, `message`, `file`, `line`, `occurrences` and timestamps), bring them over:

```
php artisan errors:import --table=error_events
```

Each keeps its fingerprint, so anything keyed to it still matches. New occurrences are grouped the new way, so an old error that happens again shows as a new one; `--status=resolved` imports them as resolved, for a clean start.

## Configuration

Everything works without publishing the config. To change more than the environment variables allow:

```
php artisan vendor:publish --tag=errors-config
```

| Variable | Default | |
|---|---|---|
| `ERRORS_ENABLED` | `true` | Record errors |
| `ERRORS_NOTIFY_MAIL` | | Addresses for new and returning errors, comma-separated |
| `ERRORS_DB_CONNECTION` | the default | The connection for the error tables |
| `ERRORS_RELEASE` | the git commit | The release each error is tagged with |
| `ERRORS_RATE_LIMIT` | `300` | Writes a minute, at most |
| `ERRORS_PATH` | `errors` | Where the pages are; empty for none |
| `ERRORS_API_ENABLED`, `ERRORS_API_TOKEN` | off | The JSON feed |

In the config file: exceptions to `ignore`, how many occurrences to keep, prune ages, the request headers kept, whether to keep IPs, the words that mark a secret, the notification channels and cooldown, and the pages' middleware. To restyle the pages, `php artisan vendor:publish --tag=errors-views`, or override the `--errors-*` CSS variables.

## For developers

### PHP API

```php
use Ruvelo\Errors\Facades\Errors;

Errors::record($e);              // a caught exception you want recorded, without the rest of report()
Errors::find(12);                // by id or fingerprint
Errors::resolve($issue);         // also ignore(), reopen()
Errors::feed(limit: 50);         // what the JSON feed returns
Errors::fingerprintUsing(fn (Throwable $e) => $e instanceof StripeException ? 'stripe' : null);
```

An exception can say which errors it's the same as by implementing `Ruvelo\Errors\Contracts\Fingerprinted`:

```php
class PaymentFailed extends RuntimeException implements Fingerprinted
{
    public function fingerprint(): ?string
    {
        return 'payment-failed:'.$this->gateway;
    }
}
```

The models are `Ruvelo\Errors\Models\Issue` (`error_issues`) and `Occurrence` (`error_occurrences`); daily counts are in `error_counts`.

### Events

| Event | When |
|---|---|
| `Ruvelo\Errors\Events\IssueCreated` | An error is seen for the first time |
| `Ruvelo\Errors\Events\IssueRegressed` | A resolved error happens again, and is open once more |

Both carry `$issue`.

### In your tests

Recording is on in tests too, which is usually what you want: `Errors::flush()` writes at once, and `Issue::count()` tells you what was reported. Turn it off with `ERRORS_ENABLED=false` in `phpunit.xml` if you'd rather not.

### Laravel Boost

The package ships guidelines for [Laravel Boost](https://github.com/laravel/boost), so AI coding assistants in your project use its API. Run `php artisan boost:install` after installing.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- Any database Laravel supports (tested on SQLite, MySQL, MariaDB and PostgreSQL)

It hasn't been tested under Octane yet.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Run `composer check` before sending a pull request.

## Credits

- [François Bultez](https://github.com/francoisbultez)

## License

MIT. See [LICENSE](LICENSE).
