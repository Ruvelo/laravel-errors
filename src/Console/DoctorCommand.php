<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Ruvelo\Errors\Capture\GitRelease;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\ErrorsServiceProvider;
use Ruvelo\Errors\Models\Monitor;
use Ruvelo\Errors\Schema as ErrorsSchema;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Reads the setup and says what would stop an error from being recorded,
 * seen or heard about. Changes nothing.
 */
final class DoctorCommand extends Command
{
    /** @var string */
    protected $signature = 'errors:doctor';

    /** @var string */
    protected $description = 'Check that errors are recorded, shown and notified as you expect';

    private int $problems = 0;

    public function handle(Errors $errors, Cache $cache): int
    {
        $this->newLine();

        $this->recording();
        $this->database();
        $this->cache($cache, $errors);
        $this->release();
        $this->notifications();
        $this->pages();
        $this->api();
        $this->extras();

        $this->newLine();

        if ($this->problems > 0) {
            $this->components->error($this->problems === 1 ? '1 thing to fix.' : "{$this->problems} things to fix.");

            return self::FAILURE;
        }

        $this->components->info('Errors are recorded. Try it: php artisan errors:test');

        return self::SUCCESS;
    }

    private function recording(): void
    {
        config('errors.enabled', true)
            ? $this->passed('Recording', 'on')
            : $this->failed('Recording', 'off (ERRORS_ENABLED=false)');

        $limit = (int) config('errors.rate_limit', 300);
        $this->passed('Rate limit', $limit > 0 ? "{$limit} writes a minute" : 'none');
    }

    private function database(): void
    {
        $name = config('errors.connection');
        $name = is_string($name) && $name !== '' ? $name : null;
        $label = $name ?? DB::getDefaultConnection().' (the app’s own)';

        try {
            DB::connection($name)->getPdo();
        } catch (Throwable $e) {
            $this->failed('Database', $label.': can’t connect ('.mb_strimwidth($e->getMessage(), 0, 120, '…').')');

            return;
        }

        $schema = Schema::connection($name);

        foreach (['error_issues', 'error_occurrences', 'error_counts'] as $table) {
            if (! $schema->hasTable($table)) {
                $this->failed('Database', "{$label}: no {$table} table. Run php artisan migrate");

                return;
            }
        }

        if (! $schema->hasColumn('error_occurrences', 'previous')) {
            $this->toCheck('Database', "{$label}: a migration is waiting. Run php artisan migrate");

            return;
        }

        $this->passed('Database', $label);
    }

    private function cache(Cache $cache, Errors $errors): void
    {
        try {
            $key = 'ruvelo-errors:doctor:'.bin2hex(random_bytes(4));
            $works = $cache->add($key, 1, 10) && (int) $cache->increment($key) === 2;
            $cache->forget($key);
        } catch (Throwable) {
            $works = false;
        }

        $works
            ? $this->passed('Cache', 'counts writes for the rate limit')
            : $this->toCheck('Cache', 'not usable: the rate limit is off, every error is written');

        if (($dropped = $errors->dropped()) > 0) {
            $this->toCheck('Dropped', "{$dropped} in the last hour, over the rate limit");
        }
    }

    private function release(): void
    {
        $configured = config('errors.release');
        $release = is_string($configured) && $configured !== '' ? $configured : GitRelease::read(base_path());

        $release !== null
            ? $this->passed('Release', $release.(is_string($configured) && $configured !== '' ? ' (ERRORS_RELEASE)' : ' (from .git)'))
            : $this->toCheck('Release', 'unknown: set ERRORS_RELEASE in your deploy to see which release an error came with');
    }

    private function notifications(): void
    {
        $mail = array_filter((array) config('errors.notifications.mail', []));
        $hooks = array_keys(array_filter([
            'Slack' => config('errors.notifications.slack'),
            'Discord' => config('errors.notifications.discord'),
            'a webhook' => config('errors.notifications.webhook'),
        ], fn ($url): bool => is_string($url) && preg_match('~^https?://\S+$~', trim($url)) === 1));

        if ($hooks !== []) {
            $this->passed('Alerts to', implode(', ', $hooks).(config('errors.notifications.webhook') && ! config('errors.notifications.webhook_secret') ? ' (the webhook is unsigned: set ERRORS_WEBHOOK_SECRET)' : ''));
        }

        $rules = count((array) config('errors.alerts', []));
        $this->passed('Alert rules', $rules === 0 ? 'none: new and back-again errors only' : $rules.' '.($rules === 1 ? 'rule' : 'rules'));

        if ($mail === []) {
            $hooks === []
                ? $this->toCheck('Notifications', 'nobody is told: set ERRORS_NOTIFY_MAIL, a Slack, Discord or webhook URL, or use Errors::notifyUsing()')
                : $this->passed('Notifications', 'no mail: only '.implode(', ', $hooks));

            return;
        }

        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);

        in_array($transport, ['log', 'array'], true)
            ? $this->toCheck('Notifications', count($mail).' '.(count($mail) === 1 ? 'address' : 'addresses').", but the mailer is {$transport}: nothing leaves the app")
            : $this->passed('Notifications', implode(', ', $mail).' by '.$mailer);
    }

    private function pages(): void
    {
        if (! Route::has('errors.index')) {
            $this->passed('Pages', 'off');

            return;
        }

        $url = route('errors.index');

        if (! app()->bound(ErrorsServiceProvider::DEFAULT_GATE)) {
            $this->passed('Pages', $url.', for whom viewErrors allows');
        } elseif (app()->environment('local')) {
            $this->passed('Pages', $url.', local only: define the viewErrors gate to open them in production');
        } else {
            $this->toCheck('Pages', $url.': nobody can see them here. Define the viewErrors gate');
        }
    }

    private function api(): void
    {
        if (! config('errors.api.enabled')) {
            return;
        }

        $token = config('errors.api.token');

        if (is_string($token) && $token !== '') {
            strlen($token) < 24
                ? $this->toCheck('API', 'the token is short: use 32 random characters or more')
                : $this->passed('API', 'on, with a token');

            return;
        }

        $middleware = array_diff((array) config('errors.api.middleware', []), ['api', 'throttle:30,1']);

        $middleware === []
            ? $this->toCheck('API', 'on, but closed: set ERRORS_API_TOKEN, or middleware that signs the caller in')
            : $this->passed('API', 'on, behind '.implode(', ', $middleware).' and viewErrors');
    }

    /** Cron monitors, browser errors and feedback, when they're on. */
    private function extras(): void
    {
        if (config('errors.crons.enabled')) {
            $scheduler = ErrorsSchema::has('error_monitors') ? Monitor::query()->where('key', Monitor::keyFor(Monitor::SCHEDULER))->value('last_started_at') : null;

            match (true) {
                ! ErrorsSchema::has('error_monitors') => $this->failed('Crons', 'on, but not migrated: php artisan migrate'),
                $scheduler === null => $this->toCheck('Crons', 'on: the scheduler hasn’t run since. Is schedule:run in the crontab?'),
                Carbon::parse((string) $scheduler)->lt(Carbon::now()->subMinutes(10)) => $this->toCheck('Crons', 'the scheduler last ran '.Carbon::parse((string) $scheduler)->diffForHumans()),
                default => $this->passed('Crons', 'the scheduler last ran '.Carbon::parse((string) $scheduler)->diffForHumans()),
            };
        }

        if (config('errors.browser.enabled')) {
            $this->passed('Browser errors', 'on: put @errorsBrowser in your layouts’ <head>');
        }

        if (config('errors.feedback.enabled')) {
            ErrorsSchema::has('error_feedback')
                ? $this->passed('Feedback', config('errors.feedback.inject', true) ? 'on the 500 page' : 'on: put @errorsFeedback in your 500 page')
                : $this->failed('Feedback', 'on, but not migrated: php artisan migrate');
        }
    }

    private function passed(string $check, string $detail): void
    {
        $this->components->twoColumnDetail($check, $this->escape($detail).' <fg=green;options=bold>OK</>');
    }

    private function toCheck(string $check, string $detail): void
    {
        $this->components->twoColumnDetail($check, $this->escape($detail).' <fg=yellow;options=bold>CHECK</>');
    }

    private function failed(string $check, string $detail): void
    {
        $this->problems++;
        $this->components->twoColumnDetail($check, $this->escape($detail).' <fg=red;options=bold>FAIL</>');
    }

    private function escape(string $text): string
    {
        return OutputFormatter::escape($text);
    }
}
