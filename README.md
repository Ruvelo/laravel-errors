<p align="center">
  <a href="https://ruvelo.github.io/laravel-errors/"><strong>Live demo</strong></a> &nbsp;&nbsp;&nbsp;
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

Built to [the Ruvelo Five](https://ruvelo.github.io/#five): compact, correct, clear, complete, customisable.

```
composer require ruvelo/laravel-errors
php artisan migrate
echo "ERRORS_NOTIFY_MAIL=you@example.com" >> .env
php artisan errors:test
```

That's all: every exception Laravel reports is now recorded, and you get an email for each new error. Open `/errors` on your local machine to see them, and [let your admins in](#who-can-see-the-pages) in production. `php artisan errors:doctor` checks the setup.

<p align="center">
  <a href="https://ruvelo.github.io/laravel-errors/"><img src="art/list.webp" alt="The list of errors: each with its count, a 14-day trend and where it comes from in the app" width="820"></a>
</p>

**[See the live demo](https://ruvelo.github.io/laravel-errors/)**: two weeks of a made-up app, recorded and rendered by the package itself.

### Why this one

- **Nothing to run or pay for.** No service, agent, client key or JavaScript build. The errors stay in your database, next to the data they're about.
- **Groups like you would.** By where the error went through *your* code, not by its line or Laravel's frames, so a deploy doesn't scatter one bug into ten.
- **Shows what led to it.** Breadcrumbs (the queries, logs, HTTP calls and jobs just before), and a breakdown of each error by release, URL, browser and the people it hit.
- **Tells you when a fix didn't hold.** A resolved error that comes back reopens as *Back again*, with the release it came back on, and you get an email.
- **Safe by default.** Query errors keep their SQL without the bound values; tokens are blanked in URLs, headers, context and messages; no bodies unless you ask, never cookies.
- **Never slows a request.** Written after the response, rate-limited, and it never throws.
- **Works like a team tool.** Assign, snooze, resolve in the next release, comment, merge; alerts to Slack, Discord or a webhook when an error spikes.
- **Beyond PHP's errors.** Opt-in: the scheduled tasks that were missed, fail or get stuck; your pages' JavaScript errors; and what people were doing, from a form on the 500 page.
- **Small.** No dependencies beyond Laravel, a handful of tables, and it all reads in an afternoon.

<p align="center">
  <img src="art/error-dark.webp" alt="An error's page in dark mode: its message, counts, trend, the exception that caused it and the stack trace with the app's code" width="600">
  &nbsp;
  <img src="art/mobile.webp" alt="The list on a phone" width="200">
</p>

## What it records

**One row per error**, however often it happens. Errors are grouped by the exception's class and the first place in **your** code it went through: the file and the function, not the line, so an edit above it doesn't make it a new error. Laravel's own frames don't count, so a broken view is grouped under its Blade file, not under the line of Laravel that rendered it. An error that never touches your code (a scheduled command that failed in its own process, a driver that can't connect) is grouped by its message, with numbers, ids and quoted values taken out.

**For each error:** how many times and how many people, a count per day, first and last seen, the last release, whether it's open, resolved or ignored, and a [breakdown](#breakdowns-and-filters) by release, environment, URL, browser, system and device.

**The last 20 occurrences**, each with:

- the stack trace, your own frames picked out with a few lines of their code, each [a link to your editor or your repository](#links-to-your-editor-and-your-code);
- what caused it: the exceptions it wraps (*Caused by*), each with its message and where your code was;
- [breadcrumbs](#breadcrumbs): what the request, job or command did just before;
- the request: method, URL, route, a few safe headers;
- the signed-in user's id (only if already loaded: it never queries for one);
- what was running: `GET /checkout`, `artisan shop:sync`, `job App\Jobs\SendInvoice (redis/emails, attempt 2)`, `schedule news:fetch`;
- the browser, system and device, read from the user agent (by [Laravel Device](https://github.com/Ruvelo/laravel-device) when it's installed);
- the release (the git commit, read from `.git`), the environment, PHP and Laravel versions;
- whatever the app put in Laravel's [`Context`](https://laravel.com/docs/context).

**Never recorded:** cookies, headers other than a short safe list, and request bodies unless you [turn them on](#request-bodies). Anything named like a password, token, secret, key, session, hash or card is blanked wherever it appears: in the URL's query and path (`/reset-password/{token}`), the headers, the context, and in messages (`Bearer …`, `mysql://user:password@…`, `token=…`). A query error keeps the database's message and the SQL with its `?` placeholders, never the values that were bound, so a failed insert doesn't store a customer's email or password hash. IP addresses only if you turn them on.

**Not errors:** 404s, validation failures, authentication and authorisation, CSRF, rate limits and any HTTP error below 500, plus Laravel's own `dontReport` list and yours.

## Breadcrumbs

What happened just before the error, oldest first, with how long before it:

```
-48.2 ms  route  POST /checkout/{order}
-41.0 ms  query  select * from "orders" where "id" = ? limit 1
-12.7 ms  http   POST https://api.stripe.com/v1/charges   status=402
 -3.1 ms  log    Charge declined for order
   0 ms   error  CardDeclined
```

The route, database queries (the SQL with its `?` placeholders, never the values), log messages, outgoing HTTP calls, queued jobs and sent mail, up to the last 40. They start afresh with each request, job and command, so a queue worker's crumbs are the current job's. They're redacted like everything else (`?api_key=[redacted]`), and the package's own queries aren't among them.

Add your own wherever they'd help:

```php
Errors::breadcrumb('payment', 'Charging the card', ['gateway' => 'stripe']);
```

Each source can be switched off in `errors.breadcrumbs`, and cache misses switched on; `ERRORS_BREADCRUMBS=false` turns them all off.

## Breakdowns and filters

Every occurrence is tagged with its release, environment, URL (the route, `GET /orders/{order}`), browser, system and device, and the signed-in user. An error's page shows how they split, *Firefox 133: 66.7 %*, and how many people it hit; each value links to the list filtered by it.

The list filters by when errors were last seen (24 hours, 7 days, 30 days), by environment and release, and by any tag (`/errors?tag=browser:Safari+18`), and sorts by the people hit.

To tag errors with your own values, name the [`Context`](https://laravel.com/docs/context) keys in the config:

```php
'tags' => ['tenant', 'plan'],
```

An error keeps at most 100 values per tag, and counts up to 10,000 people.

## Log messages as errors

`Log::error('Stock sync failed')` with no exception isn't reported to Laravel's exception handler, so by default it isn't an error here either. To record log messages at a level and above:

```
ERRORS_LOG_LEVEL=error
```

They're grouped by their wording with numbers, ids and quoted values taken out (*Payment for order 1234 timed out* and *…5678…* are one error), and their trace leads to the line that logged them. A message logged with an exception (`Log::error('...', ['exception' => $e])`) is left to that exception.

## Request bodies

Off by default. To keep the body of a request that failed, for POST, PUT, PATCH and DELETE:

```php
'request' => ['body' => true],
```

Form and JSON fields are redacted like the rest (`password`, `card_number`, `token` …), files are kept as their name, and a body over 4 KB is kept as its keys only.

## Staying out of the way

- **After the response.** In a web request the error is written once the response has gone, so the visitor waits for nothing. A fatal error that ends PHP is still written, from the shutdown handler. In the console and in queue workers it's written at once, unless a database transaction is open: then it waits for that to end, so a rollback can't take the error with it (the transaction your tests wrap themselves in doesn't count).
- **Bounded.** Messages are cut at 2,000 characters, context that comes to more than 16 KB is kept as its keys only, and every string is made valid UTF-8, so an error with binary data in it is still recorded.
- **Once per request.** The same error ten times in one request or job is one write, counting ten.
- **Storm-proof.** At most 300 writes a minute across the app (`ERRORS_RATE_LIMIT`). Past that, errors are counted as dropped and the pages say so, so a bad deploy can't fill your database or slow it down.
- **Never makes it worse.** If recording fails, one line goes to your log and that's it: it never throws, never records its own failures, never loops. To keep recording when the main database is what's failing, give it its own connection (`ERRORS_DB_CONNECTION`), an SQLite file for instance.
- **Cleans up after itself.** `errors:prune` runs daily: occurrences after 30 days, and resolved or ignored errors not seen for 90.
- **Octane-ready.** Errors are recorded in the request's own sandbox and written when it ends.

## Working on errors

Each error is **open**, **resolved** or **ignored**, and an open one can be **snoozed**.

- **Resolve** it once it's fixed. If it happens again it reopens, marked *Back again*, and you're told.
- **Resolve in next release** when the fix isn't deployed yet: occurrences on the release running now are counted but don't reopen it; one on a later release does.
- **Snooze** it for an hour, a day or a week, or until it happens 10, 100 or 1,000 more times. It leaves the Open list for the Snoozed one, and you're told when it wakes up.
- **Ignore** it to stop hearing about it. It's still counted, but its occurrences aren't kept.
- **Assign** it to yourself; the list shows who has what, and filters to *assigned to me*.
- **Comment** on it: what you found, what you tried. Comments and every change (who resolved it, when it came back, when it woke) are in the error's **Activity**.
- **Merge** errors that are the same bug: from an error's page, or by ticking them in the list. Their occurrences, counts and activity move into one, and errors like the merged ones are counted there from now on.

From the pages; the console (`errors:resolve 12 --next`, `errors:merge 12 14`); code:

```php
Errors::resolveInNextRelease($issue, by: $user);
Errors::snooze($issue, until: now()->addDay());   // or times: 100
Errors::assign($issue, $user);
Errors::comment($issue, 'Stripe times out on large carts', by: $user);
Errors::merge($issue, $other);
```

or a dashboard through the [JSON feed](#a-dashboard-over-several-apps). Assigning, snoozing, comments and merging need the 1.3 migration; until it has run, the rest works as before.

## Notifications

You're told about **new errors**, errors that **come back** after being resolved, and errors that **wake** from a snooze. A new error at most once an hour (`cooldown_minutes`); coming back or waking up is always news.

```
ERRORS_NOTIFY_MAIL=ops@example.com,you@example.com
ERRORS_SLACK_WEBHOOK=https://hooks.slack.com/services/…
ERRORS_DISCORD_WEBHOOK=https://discord.com/api/webhooks/…
ERRORS_WEBHOOK_URL=https://ops.example.com/hooks/errors
ERRORS_WEBHOOK_SECRET=a-long-random-string
```

Slack and Discord take an [incoming webhook](https://api.slack.com/messaging/webhooks) URL. Messages are shown as written: nothing in an error's message can format the post or mention `@everyone`. Your own webhook gets JSON (`kind`, `reason`, `app`, `environment`, `issue`) with `X-Errors-Signature: sha256=…`, the HMAC of `{X-Errors-Timestamp}.{body}` with your secret. Each is one POST with a 4-second timeout; a failure is a line in your log, never a lost error.

To tell users of the app, on their own channels:

```php
use Ruvelo\Errors\Facades\Errors;

Errors::notifyUsing(fn ($issue, string $kind) => User::where('is_admin', true)->get());
```

They get it on `errors.notifications.channels`: `mail` by default, `database` too if you add it. With [Ruvelo Inbox](https://github.com/Ruvelo/laravel-inbox) installed and `database` among the channels, it shows in their inbox and bell and respects their preferences, with nothing else to set up. To do something else, listen for [the events](#events).

Mail and users' notifications are sent as the error happens, by default. To leave that to a queue worker, set `ERRORS_NOTIFY_QUEUE=true` (the default queue) or a queue's name (`ERRORS_NOTIFY_QUEUE=alerts`); the notification is then a `Ruvelo\Errors\Notifications\QueuedErrorNotification`, which says the same and is stored (and filtered by inbox preferences) as an `ErrorNotification`. Slack, Discord and webhooks are still one short POST each, at once.

### Alert rules

Beside *new* and *back again*, alerts for an error that's getting worse. None by default; in `config/errors.php`:

```php
'alerts' => [
    ['occurrences' => 100, 'per' => 'hour'],          // or 'day'
    ['spike' => 5],                                    // an hour at five times its usual rate (10 or more)
    ['users' => 50, 'environment' => 'production'],    // once it has hit 50 people, in production only
],
```

Each rule alerts once per error per window (the hour, the day, or once for people), through the same channels, and shows in the error's activity. A spike is measured against the error's last 7 days, so it needs an error a day old or more. Snoozed and ignored errors don't alert.

### Weekly summary

```
ERRORS_WEEKLY_SUMMARY=true
```

Every Monday at 8:00, to the same addresses and webhooks: how many occurrences, how many new errors, how many came back or were resolved, and the five most frequent. `php artisan errors:summary --days=30` sends one now; `--print` shows it in the console.

## Cron monitors

```
ERRORS_CRONS=true
```

Every task of your schedule, watched: each run's outcome and how long it took, and when it's due next, at `/errors/crons`. You're told when a task:

- is **missed**: it was due and hadn't started 5 minutes later (`grace_minutes`), because the server was down, the scheduler stopped or the task was turned off by mistake;
- **fails** twice in a row (`failures`): an exception or a non-zero exit;
- is **stuck**: still running after an hour (`stuck_minutes`);
- and once it's **fine again**.

Through the same channels as errors: mail, Slack, Discord, your webhook (`kind`: `cron.missed`, `cron.failed`, `cron.stuck`, `cron.recovered`). A task's exception is recorded as an error too, as before. It all comes from Laravel's own scheduler events, so there's nothing to add to the tasks and no new process. Missed tasks are noticed each time `schedule:run` runs, and the page says when it last did, so a crontab line that has gone missing is the first thing you see. A task no longer in the schedule leaves the page after 30 days.

<p align="center">
  <img src="art/crons.webp" alt="The crons page: each scheduled task with its last 30 runs as green and red marks, how long it took and when it's due next" width="820">
</p>

## Browser errors

```
ERRORS_BROWSER=true
```

```blade
<head>
    @errorsBrowser
    …
</head>
```

The JavaScript errors of your pages, in the same list as the app's: each uncaught error and unhandled promise rejection, with its stack trace (from Chrome, Firefox and Safari), the page it happened on, the browser and the signed-in user. A *Browser* badge tells them apart. The script is about 1 KB, inline (with your [CSP nonce](https://laravel.com/docs/vite#content-security-policy-csp-nonce) when Vite has one), with nothing to build or install, and sends at most 10 errors a page, by `sendBeacon`, so it never slows the page.

They're grouped by the error's type, its message and your file, without the hash a build gives it, so `app-BxK3d9aF.js` is still `app.js` after a deploy. The endpoint only hears your own site's pages, 16 KB at most, 10 a minute from one address (`per_minute`). Extensions, bots, `Script error.` (another site's script the browser won't describe) and `ResizeObserver` warnings are left out. To leave out more, add strings to `browser.ignore`; to keep only a share of pages, set `browser.sample` (`0.25` is one page in four).

## Feedback on the error page

```
ERRORS_FEEDBACK=true
```

When something breaks, the 500 page asks what the person was doing, with their name and email if they want to give them. What they write shows on the error it's about, and goes to your channels at most once an hour per error, by mail with *Reply-To* set to them. The form is added to Laravel's 500 page, or to yours, before `</body>`; it's left out with `APP_DEBUG` on. To place it yourself, put `@errorsFeedback` in `resources/views/errors/500.blade.php` and set `feedback.inject` to `false`. For a form of your own, post `token` (from `Errors::lastEventToken()`), `comments`, `name` and `email` to `/errors/feedback`. A token is good once, for a day, and only for the error that page showed.

## Who can see the pages

The pages are at `/errors` and, as with Telescope and Horizon, only in the `local` environment until you say otherwise. Define the `viewErrors` gate, in a service provider's `boot()`:

```php
Gate::define('viewErrors', fn (User $user) => $user->is_admin);
```

The list filters by status, searches exceptions, messages and files, sorts by latest, most frequent or most people, shows each error's last 14 days and who it's assigned to, and acts on the errors you tick. An error's page has its trace with your code expanded and the framework folded away, what caused it, its breadcrumbs, the request and context of each of its last occurrences, its last 30 days and breakdown, the buttons to [work on it](#working-on-errors), and its activity. **Copy as Markdown** puts the error, its request, causes and your frames on the clipboard, ready for an issue, a chat or a pull request. The pages are never framed or cached.

## In your app's look

Two lines in `.env` put the pages inside your own layout, under your header and above your footer:

```
ERRORS_LAYOUT=layouts.app
ERRORS_SECTION=content
```

`ERRORS_LAYOUT` is your Blade layout and `ERRORS_SECTION` the section it prints the page in (`content` by default). The styles are printed at the top of the page; set `ERRORS_HEAD_SECTION=head` to put them in your layout's `<head>` section instead. If your layout itself fails to render, the page is shown on its own instead, and the failure is in the list.

Then give them your colours, once, in your own CSS:

```css
:root {
    --ruvelo-bg: var(--your-background);
    --ruvelo-ink: var(--your-text);
    --ruvelo-line: var(--your-borders);
    --ruvelo-muted: var(--your-secondary-text);
    --ruvelo-accent: var(--your-brand);
    --ruvelo-on-accent: #fff;            /* text on the accent */
    --ruvelo-font: var(--your-font);
    --ruvelo-mono: var(--your-code-font);
    --ruvelo-radius: 10px;
    --ruvelo-button-radius: 999px;       /* buttons: pills unless you set this or --ruvelo-radius */
}
```

Point them at your own variables and the pages follow your dark mode, whatever switches it; the [feedback form](#feedback-on-the-error-page) takes the accent, font and radius too. Every one is optional. The pages don't change the rest of yours: their rules only apply inside `.ruvelo-errors` and carry no extra weight, so any rule of yours wins.

These settings are shared by every Ruvelo package with pages: `RUVELO_LAYOUT`, `RUVELO_SECTION` and `RUVELO_HEAD_SECTION` work for all of them, and the `ERRORS_*` ones override them here alone. Nothing is copied into your app, so updates keep working.

## Links to your editor and your code

Each of your frames can open in your editor, at its line, and in your repository, at the release the error ran:

```
ERRORS_EDITOR=phpstorm                      # or vscode, cursor, zed, sublime… (Laravel's app.editor works too)
ERRORS_EDITOR_PATH=/Users/you/Code/shop     # your checkout, when the app runs elsewhere
ERRORS_REPOSITORY=https://github.com/acme/shop
```

With `ERRORS_REPOSITORY` (GitHub, GitLab or Bitbucket), frames link to the code at the occurrence's release, and an error's page has **Create issue**, filled in with the error. For anything else, `ERRORS_SOURCE_URL` takes a template: `https://code.acme.test/shop/{release}/{file}#{line}`.

## The console

| Command | |
|---|---|
| `errors:list` | The open errors, latest first. `--status=resolved\|ignored\|all`, `--limit=`, `--json` |
| `errors:show 12` | An error and the trace of its latest occurrence. By id or fingerprint; `--json` |
| `errors:doctor` | Checks recording, the database and its migrations, the cache, the release, who is told and who can see the pages |
| `errors:resolve 12 14`, `errors:ignore 12`, `errors:reopen 12` | Change errors' status; `errors:resolve --next` resolves in the next release |
| `errors:merge 12 14 15` | Merges 14 and 15 into 12 |
| `errors:summary` | Sends the [summary](#weekly-summary) of the last days; `--days=`, `--print` |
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

Each keeps its fingerprint, so anything keyed to it still matches. New occurrences are grouped the new way, so an old error that happens again shows as a new one; `--status=resolved` imports them as resolved, for a clean start (or `--status=ignored`). Importing twice skips what's already there.

## Configuration

Everything works without publishing the config. To change more than the environment variables allow:

```
php artisan vendor:publish --tag=errors-config
```

| Variable | Default | |
|---|---|---|
| `ERRORS_ENABLED` | `true` | Record errors |
| `ERRORS_NOTIFY_MAIL` | | Addresses for new and returning errors, comma-separated |
| `ERRORS_NOTIFY_QUEUE` | | `true` or a queue's name to [queue the notifications](#notifications) |
| `ERRORS_SLACK_WEBHOOK`, `ERRORS_DISCORD_WEBHOOK` | | [Slack and Discord](#notifications) |
| `ERRORS_WEBHOOK_URL`, `ERRORS_WEBHOOK_SECRET` | | A signed JSON webhook of your own |
| `ERRORS_WEEKLY_SUMMARY` | `false` | The [weekly summary](#weekly-summary) |
| `ERRORS_CRONS` | `false` | [Cron monitors](#cron-monitors) |
| `ERRORS_BROWSER` | `false` | [Browser errors](#browser-errors) |
| `ERRORS_FEEDBACK` | `false` | [Feedback on the error page](#feedback-on-the-error-page) |
| `ERRORS_DB_CONNECTION` | the default | The connection for the error tables |
| `ERRORS_RELEASE` | the git commit | The release each error is tagged with |
| `ERRORS_RATE_LIMIT` | `300` | Writes a minute, at most |
| `ERRORS_BREADCRUMBS` | `true` | [Breadcrumbs](#breadcrumbs) |
| `ERRORS_LOG_LEVEL` | | [Log messages](#log-messages-as-errors) at this level and above are errors |
| `ERRORS_PATH` | `errors` | Where the pages are; empty for none |
| `ERRORS_LAYOUT`, `ERRORS_SECTION` | `RUVELO_*` | The pages [in your app's layout](#in-your-apps-look) |
| `ERRORS_API_ENABLED`, `ERRORS_API_TOKEN` | off | The JSON feed |
| `ERRORS_EDITOR`, `ERRORS_EDITOR_PATH` | `app.editor` | [Links to your editor](#links-to-your-editor-and-your-code) |
| `ERRORS_REPOSITORY`, `ERRORS_SOURCE_URL` | | Links to your code, and Create issue |

In the config file: exceptions to `ignore`, how many occurrences to keep, prune ages (and `prune.schedule` to run it yourself), the request headers kept, whether to keep IPs and [bodies](#request-bodies), the breadcrumb sources, the Context keys to [tag](#breakdowns-and-filters) with, the words that mark a secret, the notification channels and cooldown, [alert rules](#alert-rules), the crons' grace, failures and stuck times, the browser errors' sample, rate and ignore list, and the pages' middleware. To put the pages in your app's look, see [In your app's look](#in-your-apps-look); to change them beyond that, `php artisan vendor:publish --tag=errors-views` (you then keep the copies up to date yourself).

### Translations

The pages follow the app's locale. They ship in English; to translate them or change a word, publish the strings to `lang/vendor/ruvelo-errors/{locale}/dashboard.php`:

```
php artisan vendor:publish --tag=errors-lang
```

The feedback form on the error page uses plain `__()` strings, so it's translated by your `lang/{locale}.json`. With a [Content Security Policy](https://laravel.com/docs/vite#content-security-policy-csp-nonce), the pages' inline style and scripts carry `Vite::cspNonce()`, and there are no inline `style` or `on…` attributes.

## For developers

### PHP API

```php
use Ruvelo\Errors\Facades\Errors;

Errors::record($e);              // a caught exception you want recorded, without the rest of report()
Errors::find(12);                // by id or fingerprint
Errors::resolve($issue);         // also resolveInNextRelease(), ignore(), reopen(), snooze(), assign(), comment(), merge()
Errors::feed(limit: 50);         // what the JSON feed returns
Errors::lastEventToken();        // for your own 500 page's feedback form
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

The models are `Ruvelo\Errors\Models\Issue` (`error_issues`), `Occurrence` (`error_occurrences`), `Activity` (`error_activity`), `Monitor` (`error_monitors`) and `Feedback` (`error_feedback`); daily counts are in `error_counts`, tag counts in `error_tags`, merged fingerprints in `error_aliases`.

### Events

| Event | When |
|---|---|
| `Ruvelo\Errors\Events\IssueCreated` | An error is seen for the first time |
| `Ruvelo\Errors\Events\IssueRegressed` | A resolved error happens again, and is open once more |
| `Ruvelo\Errors\Events\IssueWoke` | A snoozed error happens after its snooze ran out |
| `Ruvelo\Errors\Events\IssueResolved` | An error is resolved (`$release` is set when resolved in the release after it) |
| `Ruvelo\Errors\Events\IssueIgnored` | An error is ignored |
| `Ruvelo\Errors\Events\IssueReopened` | An error is reopened by hand |
| `Ruvelo\Errors\Events\IssueAssigned` | An error is assigned (`$assignee`), or unassigned (`$assignee` is null) |
| `Ruvelo\Errors\Events\IssueSnoozed` | An error is snoozed |
| `Ruvelo\Errors\Events\MonitorMissed` | A scheduled task was due and didn't start (`$due`) |
| `Ruvelo\Errors\Events\MonitorFailed` | A scheduled task failed `crons.failures` times in a row (`$failures`) |
| `Ruvelo\Errors\Events\MonitorStuck` | A scheduled task has run past `crons.stuck_minutes` |
| `Ruvelo\Errors\Events\MonitorRecovered` | A missed, failing or stuck task ran fine again |

The issue events carry `$issue`, and those from someone's action `$by` (the user, or null from code and the console); the monitor events carry `$monitor`. Monitor events fire with their alert: once, until the task is fine again.

### In your tests

Recording is on in tests too, which is usually what you want: an error your code reports is one you can assert on.

```php
use Ruvelo\Errors\Facades\Errors;

$this->post('/checkout')->assertServerError();

Errors::assertRecorded(PaymentFailed::class);
Errors::assertRecorded(PaymentFailed::class, fn ($issue) => str_contains($issue->message, 'declined'));
Errors::assertNotRecorded(QueryException::class);
Errors::assertNothingRecorded();
```

They write what's waiting first, and when they fail, they say what was recorded instead. Turn recording off with `ERRORS_ENABLED=false` in `phpunit.xml` if you'd rather not.

### Laravel Boost

The package ships guidelines for [Laravel Boost](https://github.com/laravel/boost), so AI coding assistants in your project use its API. Run `php artisan boost:install` after installing.

## Compared with

| | Laravel Errors | Sentry, Flare | Nightwatch | Telescope | Pulse |
|---|---|---|---|---|---|
| Where errors live | Your database | Their service (Sentry can be self-hosted) | Laravel's service | Your database | Your database |
| Made for | Production errors | Production errors, and more | Production monitoring | Local debugging | Production metrics |
| Grouping, resolve, *Back again* | Yes | Yes | Yes | No | No |
| Trace, request and context per occurrence | Last 20 per error | Yes | Yes | Every request | No |
| Breadcrumbs, breakdown by tag, people hit | Yes | Yes | Partly | No | No |
| Assign, snooze, resolve in next release, comments, merge | Yes | Yes | Partly | No | No |
| Alerts | Mail, Slack, Discord, webhooks, your users' channels; thresholds and spikes | Many integrations | Yes | No | No |
| Cron monitors: missed, failing, stuck | Yes | Sentry | Scheduled tasks | No | No |
| Browser JavaScript errors | Yes | Yes | No | No | No |
| Feedback from the error page | Yes | Sentry | No | No | No |
| Performance tracing, session replay | No | Yes | Performance | No | Slow requests, queries |
| To set up | `composer require` | An account and a key | An account and an agent | `composer require` | `composer require` |
| Cost | Free | Plans, some with a free tier | Plans, some with a free tier | Free | Free |

If you need performance tracing, session replay or tracing across services, a service is the better fit. If you want to know what breaks in your Laravel app, in your app, this is enough, and it costs a migration.

## Going to production

1. `php artisan migrate`, then `php artisan errors:test`: the test error should show at `/errors`.
2. Set `ERRORS_NOTIFY_MAIL`, and check your mailer really sends (`errors:doctor` says when it's `log`).
3. Define the [`viewErrors` gate](#who-can-see-the-pages): without it, nobody sees the pages in production.
4. Deploying without `.git` (a build artifact, Vapor, a Docker image)? Set `ERRORS_RELEASE` to the commit or version, or errors won't say which release they came with.
5. Optional: a separate `ERRORS_DB_CONNECTION`, so errors are still recorded when the main database is the problem.
6. Run `php artisan errors:doctor`.

## Questions

**What isn't captured?** What Laravel doesn't report: errors in `dontReport`, the ordinary outcomes listed [above](#what-it-records), and errors your code catches without `report()`. A PHP fatal error is written from the shutdown handler; a process killed from outside (out-of-memory killer, a timeout's `SIGKILL`) can't be. Errors in JavaScript aren't seen.

**How much space does it take?** An occurrence is typically 5 to 15 KB, and only the last 20 of each error are kept, pruned after 30 days. A hundred distinct errors stay under 30 MB, however often they happen.

**Will an error storm hurt my database?** No more than 300 writes a minute (`ERRORS_RATE_LIMIT`), and an error repeated in one request is one write. Past the limit errors are only counted, and the pages say how many were dropped.

**Does it work with queues, the scheduler and Octane?** Yes: a job's or a task's errors say which one was running, and under Octane each request's errors are written when it ends.

**Can a dashboard watch several apps?** Each app can serve a [JSON feed](#a-dashboard-over-several-apps), with resolve, ignore and reopen.

**Is it safe to open in production?** The pages are behind your `viewErrors` gate, sent with no-cache and no-framing headers, and show nothing the redaction removed. The feed needs a token or your own authentication and the gate. Report a security issue privately: see [SECURITY.md](https://github.com/Ruvelo/.github/blob/main/SECURITY.md).

**How do I remove it?** `composer remove ruvelo/laravel-errors`, then drop the `error_counts`, `error_occurrences` and `error_issues` tables (in that order) and the package's rows in `migrations`.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- Any database Laravel supports (tested on SQLite, MySQL, MariaDB and PostgreSQL)

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Run `composer check` before sending a pull request.

## Credits

- [François Bultez](https://github.com/francoisbultez)

## License

MIT. See [LICENSE](LICENSE).
