<?php

declare(strict_types=1);

return [

    /*
    | Record errors. Off, nothing is written and the pages stay reachable.
    */
    'enabled' => env('ERRORS_ENABLED', true),

    /*
    | The database connection for the error tables; null is the default one.
    | A separate connection (an SQLite file, say) keeps recording when the
    | main database is what's failing.
    */
    'connection' => env('ERRORS_DB_CONNECTION'),

    /*
    | Exceptions never recorded, on top of Laravel's own dontReport list and
    | the ordinary outcomes of a public app (404s, validation, auth, CSRF,
    | rate limits, any HTTP error below 500).
    */
    'ignore' => [
        // App\Exceptions\PaymentDeclined::class,
    ],

    /*
    | The deploy each error comes from. Null reads the git commit of the
    | app's checkout (.git/HEAD), which is what a git-pull deploy gives you.
    */
    'release' => env('ERRORS_RELEASE'),

    /*
    | At most this many writes a minute, across the app: during an error
    | storm the rest are counted as dropped, not written.
    */
    'rate_limit' => (int) env('ERRORS_RATE_LIMIT', 300),

    /*
    | The latest occurrences kept per error, with their trace and request.
    */
    'occurrences_per_issue' => 20,

    /*
    | errors:prune runs daily: occurrences older than this many days go,
    | and resolved or ignored errors not seen for this many days. Set
    | schedule to false to run it yourself.
    */
    'prune' => [
        'schedule' => true,
        'occurrences_after_days' => 30,
        'issues_after_days' => 90,
    ],

    /*
    | What happened before an error, shown on its page: the last queries
    | (their SQL, never the values), log lines, HTTP calls, queued jobs and
    | mails of the request, job or command. Cache misses are off: noisy.
    */
    'breadcrumbs' => [
        'enabled' => env('ERRORS_BREADCRUMBS', true),
        'max' => 40,
        'queries' => true,
        'logs' => true,
        'http' => true,
        'jobs' => true,
        'mail' => true,
        'cache' => false,
    ],

    /*
    | What an error's occurrences are counted by, for its breakdowns and the
    | list's filters: release, environment, URL, browser, system, device and
    | user always; add Context keys of your own (Context::add('tenant', …)).
    */
    'tags' => [
        // 'tenant',
    ],

    /*
    | Log messages at this level or above, logged without an exception
    | (Log::error('Payout failed')), recorded as errors too. Null: off.
    */
    'logs' => env('ERRORS_LOG_LEVEL'),

    /*
    | Request data kept with each occurrence. Cookies never are; bodies only
    | with body on.
    | Any key that looks like a secret is blanked everywhere: headers,
    | query strings, context. Words of five letters or more match anywhere in
    | a key (user_password); shorter ones as a whole word of it (api_key,
    | apiKey, but not monkey).
    */
    'request' => [
        'headers' => ['user-agent', 'referer', 'accept', 'content-type', 'accept-language'],
        'ip' => false,
        // The form or JSON fields of a POST, PUT or PATCH, secrets blanked, up to 4 KB.
        'body' => false,
    ],

    'redact' => ['password', 'passwd', 'pwd', 'secret', 'token', 'key', 'apikey', 'auth', 'authorization', 'cookie', 'session', 'credential', 'private', 'card', 'cvv', 'cvc', 'iban', 'ssn', 'signature', 'otp', 'pin', 'hash', 'jwt'],

    /*
    | New errors, errors that come back after being resolved, errors that
    | wake from a snooze, and alerts. Mail goes to these addresses;
    | Errors::notifyUsing() adds users of your app (who then get it in their
    | database or Ruvelo Inbox notifications). Slack and Discord take an
    | incoming webhook URL; webhook gets JSON, signed with webhook_secret.
    | queue: null sends mail and users' notifications at once, as the error
    | happens; true queues them on the default queue, or give a queue name.
    */
    'notifications' => [
        'mail' => array_values(array_filter(array_map('trim', explode(',', (string) env('ERRORS_NOTIFY_MAIL', ''))))),
        'channels' => ['mail'],
        'cooldown_minutes' => 60,
        'queue' => env('ERRORS_NOTIFY_QUEUE'),
        'slack' => env('ERRORS_SLACK_WEBHOOK'),
        'discord' => env('ERRORS_DISCORD_WEBHOOK'),
        'webhook' => env('ERRORS_WEBHOOK_URL'),
        'webhook_secret' => env('ERRORS_WEBHOOK_SECRET'),
    ],

    /*
    | Alerts beside "new" and "back again", through the same channels. None
    | by default. Each rule alerts once per error per window:
    |
    |   ['occurrences' => 100, 'per' => 'hour'],   // or 'day'
    |   ['spike' => 5],                             // an hour five times its usual rate (and 10 or more)
    |   ['users' => 50],                            // once it has hit 50 people
    |
    | Add 'environment' => 'production' to a rule to only alert there.
    */
    'alerts' => [],

    /*
    | A summary of the week (new errors, those that came back, the most
    | frequent), on Monday morning to the same channels. Off by default:
    | php artisan errors:summary sends it at any time.
    */
    'summary' => [
        'weekly' => (bool) env('ERRORS_WEEKLY_SUMMARY', false),
    ],

    /*
    | Browser errors: @errorsBrowser in a layout's <head> sends each uncaught
    | JavaScript error and unhandled rejection to the app, listed with its
    | own. Off by default. Only the site's own pages are heard, per_minute
    | from one address; sample keeps a share of pages (1.0 is all); ignore
    | leaves out errors whose message or stack contains one of its strings.
    */
    'browser' => [
        'enabled' => (bool) env('ERRORS_BROWSER', false),
        'path' => 'errors/browser',
        'sample' => 1.0,
        'per_minute' => 10,
        'ignore' => [],
    ],

    /*
    | Feedback: a short form on the 500 page ("what were you doing?") whose
    | answers show on the error they're about, and go to the same channels,
    | once an hour per error. Off by default. inject adds it to the error
    | page before </body>; with your own page, put @errorsFeedback in it.
    */
    'feedback' => [
        'enabled' => (bool) env('ERRORS_FEEDBACK', false),
        'path' => 'errors/feedback',
        'inject' => true,
    ],

    /*
    | Cron monitors: every scheduled task's runs, at /errors/crons. Off by
    | default. A task that's missed (due, and not started grace_minutes
    | later), fails `failures` times in a row, or runs past stuck_minutes
    | alerts through the same channels, and again once it's fine.
    */
    'crons' => [
        'enabled' => (bool) env('ERRORS_CRONS', false),
        'grace_minutes' => 5,
        'stuck_minutes' => 60,
        'failures' => 2,
    ],

    /*
    | Links from an error's page. editor opens a frame in your editor
    | (phpstorm, vscode, cursor, zed, sublime… or a URL with {path} and
    | {line}; null uses app.editor), from editor_path: your checkout, when
    | it isn't where the app runs. repository (https://github.com/acme/shop,
    | GitLab or Bitbucket) links frames to the code at the error's release,
    | and adds "Create issue". source overrides the frame link, with
    | {release}, {file} and {line}.
    */
    'links' => [
        'editor' => env('ERRORS_EDITOR'),
        'editor_path' => env('ERRORS_EDITOR_PATH'),
        'repository' => env('ERRORS_REPOSITORY'),
        'source' => env('ERRORS_SOURCE_URL'),
    ],

    /*
    | The pages. Who may see them is the viewErrors gate: by default, anyone
    | in the local environment only. Define it to open them in production:
    | Gate::define('viewErrors', fn (User $user) => $user->is_admin);
    */
    'path' => env('ERRORS_PATH', 'errors'),
    'middleware' => ['web'],

    /*
    | The pages inside your own layout, under your header and in your colours
    | (the --ruvelo-* CSS variables, see the README). Name the layout and the
    | section it prints pages in; the styles go in `head_section` if you name
    | one, else at the top of the page. The RUVELO_* settings are shared by
    | every Ruvelo package with pages. Unset, the pages stand on their own.
    */
    'layout' => [
        'view' => env('ERRORS_LAYOUT', env('RUVELO_LAYOUT')),
        'section' => env('ERRORS_SECTION', env('RUVELO_SECTION', 'content')),
        'head_section' => env('ERRORS_HEAD_SECTION', env('RUVELO_HEAD_SECTION')),
    ],

    /*
    | A JSON feed for a dashboard that watches several apps, and the calls to
    | resolve, ignore and reopen from it. Off by default. With a token, it
    | needs `Authorization: Bearer <token>`; without one, give middleware
    | that signs the caller in (auth:sanctum), and the viewErrors gate decides.
    */
    'api' => [
        'enabled' => env('ERRORS_API_ENABLED', false),
        'path' => 'api/errors',
        'token' => env('ERRORS_API_TOKEN'),
        'middleware' => ['api', 'throttle:30,1'],
    ],

];
