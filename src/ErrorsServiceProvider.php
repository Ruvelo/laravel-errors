<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Closure;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Ruvelo\Errors\Alerts\Rules;
use Ruvelo\Errors\Capture\Breadcrumbs;
use Ruvelo\Errors\Capture\Fingerprint;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\Crons\Monitors;
use Ruvelo\Errors\Exceptions\LoggedError;
use Ruvelo\Errors\Feedback\Form;
use Ruvelo\Errors\Http\Controllers\ApiController;
use Ruvelo\Errors\Http\Controllers\BrowserController;
use Ruvelo\Errors\Http\Controllers\CronsController;
use Ruvelo\Errors\Http\Controllers\FeedbackController;
use Ruvelo\Errors\Http\Controllers\IssuesController;
use Ruvelo\Errors\Http\Middleware\ApiToken;
use Ruvelo\Errors\Http\Middleware\Authorize;
use Throwable;

class ErrorsServiceProvider extends ServiceProvider
{
    /** Bound when the app hasn't defined viewErrors and the package's local-only gate stands in. */
    public const DEFAULT_GATE = 'ruvelo-errors.default-gate';

    /**
     * The web group's CSRF check, by its names across Laravel versions: the
     * public endpoints are sealed otherwise (a same-site Origin, a token).
     * Its subclasses go with it, App\\Http\\Middleware\\VerifyCsrfToken too.
     */
    private const CSRF = [
        'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
        'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/errors.php', 'errors');

        $this->app->singleton(StackTrace::class, fn ($app) => new StackTrace($app->basePath()));
        $this->app->singleton(Fingerprint::class);
        $this->app->singleton(Notifier::class);
        $this->app->singleton(Workflow::class);
        $this->app->singleton(Writer::class, fn ($app) => new Writer(
            $app['cache']->store(),
            $app['events'],
            $app->make(Notifier::class),
            $app->make(Workflow::class),
            new Rules($app['cache']->store(), $app->make(Notifier::class), $app->make(Workflow::class)),
        ));
        $this->app->singleton(Breadcrumbs::class);
        $this->app->singleton(Recorder::class);
        $this->app->singleton(Errors::class);
        $this->app->singleton(Monitors::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'ruvelo-errors');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'ruvelo-errors');

        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (Throwable $e): void {
                    $this->app->make(Recorder::class)->capture($e);
                });
            }
        });

        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->directive('errorsBrowser', fn (): string => '<?php echo \\Ruvelo\\Errors\\Browser\\Script::render(); ?>');
            $blade->directive('errorsFeedback', fn (): string => '<?php echo \\Ruvelo\\Errors\\Feedback\\Form::render(); ?>');
        });

        $this->listen();
        $this->gate();
        $this->routes();

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\ListCommand::class,
                Console\ShowCommand::class,
                Console\ResolveCommand::class,
                Console\IgnoreCommand::class,
                Console\ReopenCommand::class,
                Console\PruneCommand::class,
                Console\TestCommand::class,
                Console\ImportCommand::class,
                Console\DoctorCommand::class,
                Console\SummaryCommand::class,
                Console\MergeCommand::class,
            ]);

            $this->publishes([__DIR__.'/../config/errors.php' => $this->app->configPath('errors.php')], 'errors-config');
            $this->publishes([__DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/ruvelo-errors')], 'errors-views');
            $this->publishes([__DIR__.'/../lang' => $this->app->langPath('vendor/ruvelo-errors')], 'errors-lang');

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                if (config('errors.prune.schedule', true)) {
                    $schedule->command('errors:prune')->daily()->name('errors:prune')->withoutOverlapping()->onOneServer();
                }

                if (config('errors.summary.weekly', false)) {
                    $schedule->command('errors:summary')->weeklyOn(1, '8:00')->name('errors:summary')->onOneServer();
                }
            });
        }
    }

    /** What was running when an error happened: a command, a job, a scheduled task. */
    private function listen(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $recorder = fn (): Recorder => $this->app->make(Recorder::class);

        $this->on($events, CommandStarting::class, fn (CommandStarting $event) => $recorder()->commandStarting((string) $event->command));
        $this->on($events, CommandFinished::class, fn () => $recorder()->commandFinished());

        // A failing job is reported after JobFailed, so the job is only
        // forgotten when it succeeded or the worker moves on.
        $this->on($events, JobProcessing::class, fn (JobProcessing $event) => $recorder()->job($event->job->resolveName(), $event->connectionName, $event->job->getQueue(), $event->job->attempts()));
        $this->on($events, [JobProcessed::class, Looping::class], fn () => $recorder()->job(null));

        // Likewise, a failing task is reported after ScheduledTaskFailed.
        $this->on($events, ScheduledTaskStarting::class, fn (ScheduledTaskStarting $event) => $recorder()->task($event->task->getSummaryForDisplay()));
        $this->on($events, [ScheduledTaskFinished::class, ScheduledTaskSkipped::class], fn () => $recorder()->task(null));

        $this->crons($events);

        $this->on($events, RequestHandled::class, function (RequestHandled $event): void {
            if (config('errors.feedback.enabled', false)) {
                Form::inject($event->response);
            }
        });

        // Laravel reports a failed job's or task's exception after saying it
        // failed: the next error is still theirs, and then they're over.
        $this->on($events, [JobExceptionOccurred::class, JobFailed::class, ScheduledTaskFailed::class], fn () => $recorder()->sourceFailed());

        $this->breadcrumbs($events);
        $this->logs($events);

        // An error recorded inside a database transaction waits for it to end,
        // so a rollback can't take the error with it.
        $this->on($events, [TransactionCommitted::class, TransactionRolledBack::class], function (): void {
            if ($this->app->resolved(Recorder::class)) {
                $this->app->make(Recorder::class)->transactionEnded();
            }
        });
    }

    /** Cron monitors (errors.crons): every scheduled task's runs. */
    private function crons(Dispatcher $events): void
    {
        // Read as each event comes: the scheduler's events are few.
        $monitors = function (): ?Monitors {
            return Monitors::enabled() ? $this->app->make(Monitors::class) : null;
        };

        $this->on($events, ScheduledTaskStarting::class, fn (ScheduledTaskStarting $event) => $monitors()?->starting($event->task));
        $this->on($events, ScheduledTaskFinished::class, fn (ScheduledTaskFinished $event) => $monitors()?->finished($event->task, (float) $event->runtime));
        $this->on($events, ScheduledBackgroundTaskFinished::class, fn (ScheduledBackgroundTaskFinished $event) => $monitors()?->finished($event->task, 0.0));
        $this->on($events, ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => $monitors()?->failed($event->task));
        $this->on($events, ScheduledTaskSkipped::class, fn (ScheduledTaskSkipped $event) => $monitors()?->skipped($event->task));
        $this->on($events, CommandStarting::class, function (CommandStarting $event) use ($monitors): void {
            if ($event->command === 'schedule:run') {
                $monitors()?->check($this->app->make(Schedule::class));
            }
        });
    }

    /**
     * What happened before an error, kept for the error's page. Each source
     * can be turned off in errors.breadcrumbs; the buffer is emptied as each
     * request, job and command starts.
     */
    private function breadcrumbs(Dispatcher $events): void
    {
        if (! config('errors.breadcrumbs.enabled', true)) {
            return;
        }

        $crumbs = fn (): Breadcrumbs => $this->app->make(Breadcrumbs::class);
        $on = fn (string $source): bool => (bool) config("errors.breadcrumbs.{$source}", true);

        $this->on($events, 'Laravel\Octane\Events\RequestReceived', fn () => $crumbs()->reset());

        $this->on($events, JobProcessing::class, function (JobProcessing $event) use ($crumbs): void {
            // A sync job runs inside the request or command that dispatched it: its crumbs go on.
            if ($event->connectionName !== 'sync') {
                $crumbs()->reset();
            }

            $crumbs()->add('job', 'Processing '.$event->job->resolveName(), array_filter(['queue' => $event->job->getQueue(), 'attempt' => $event->job->attempts()]));
        });

        $this->on($events, CommandStarting::class, function (CommandStarting $event) use ($crumbs): void {
            $crumbs()->reset();
            $crumbs()->add('command', 'artisan '.($event->command ?? ''));
        });

        $this->on($events, RouteMatched::class, function (RouteMatched $event) use ($crumbs): void {
            $crumbs()->reset();
            $crumbs()->add('route', $event->request->method().' /'.ltrim($event->route->uri(), '/'), array_filter(['name' => $event->route->getName()]));
        });

        if ($on('queries')) {
            $this->on($events, QueryExecuted::class, function (QueryExecuted $event) use ($crumbs): void {
                // The package's own reads and writes aren't what happened before.
                if (str_contains($event->sql, 'error_') && preg_match('/\berror_(issues|occurrences|counts|tags|activity|aliases|monitors|feedback)\b/', $event->sql) === 1) {
                    return;
                }

                $data = ['ms' => round((float) $event->time, 1)];

                if ($event->connectionName !== config('database.default')) {
                    $data['connection'] = $event->connectionName;
                }

                $crumbs()->add('query', $event->sql, $data);
            });
        }

        if ($on('logs')) {
            $this->on($events, MessageLogged::class, function (MessageLogged $event) use ($crumbs): void {
                if (! str_starts_with((string) $event->message, 'Ruvelo Errors')) {
                    $crumbs()->add('log', (string) $event->message, [], $event->level);
                }
            });
        }

        if ($on('http')) {
            // URLs are redacted with the rest, only if an error keeps them.
            $this->on($events, ResponseReceived::class, fn (ResponseReceived $event) => $crumbs()->add('http', $event->request->method().' '.$event->request->url(), ['status' => $event->response->status()], $event->response->failed() ? 'warning' : 'info'));
            $this->on($events, ConnectionFailed::class, fn (ConnectionFailed $event) => $crumbs()->add('http', $event->request->method().' '.$event->request->url(), ['status' => 'no response'], 'error'));
        }

        if ($on('jobs')) {
            $this->on($events, JobQueued::class, fn (JobQueued $event) => $crumbs()->add('job', 'Queued '.(is_object($event->job) ? $event->job::class : (string) $event->job), array_filter(['connection' => $event->connectionName])));
        }

        if ($on('mail')) {
            $this->on($events, MessageSent::class, function (MessageSent $event) use ($crumbs): void {
                $to = count($event->message->getTo());
                $crumbs()->add('mail', 'Mail sent to '.$to.' '.($to === 1 ? 'recipient' : 'recipients'));
            });
        }

        if (config('errors.breadcrumbs.cache', false)) {
            $this->on($events, CacheMissed::class, fn (CacheMissed $event) => $crumbs()->add('cache', 'Missed '.$event->key));
        }
    }

    /**
     * With errors.logs set to a level, log messages at that level or above
     * that carry no exception are recorded as errors too.
     */
    private function logs(Dispatcher $events): void
    {
        $level = config('errors.logs');

        if (! is_string($level) || $level === '') {
            return;
        }

        $this->on($events, MessageLogged::class, function (MessageLogged $event) use ($level): void {
            if (($event->context['exception'] ?? null) instanceof Throwable || str_starts_with((string) $event->message, 'Ruvelo Errors')) {
                return;
            }

            if (LoggedError::severity($event->level) >= LoggedError::severity($level)) {
                $this->app->make(Recorder::class)->capture(new LoggedError($event->level, (string) $event->message));
            }
        });
    }

    /**
     * Every listener of the package runs inside the app's own work (its
     * queries, jobs, commands, logs): whatever goes wrong in one, that work
     * goes on.
     *
     * @param  string|list<string>  $event
     */
    private function on(Dispatcher $events, string|array $event, Closure $handler): void
    {
        $events->listen($event, function (...$payload) use ($handler): void {
            try {
                $handler(...$payload);
            } catch (Throwable) {
                // Nothing to record it with that wouldn't risk the same again.
            }
        });
    }

    /** Local only, until the app defines viewErrors itself. */
    private function gate(): void
    {
        $this->app->booted(function (): void {
            if (! Gate::has('viewErrors')) {
                $this->app->instance(self::DEFAULT_GATE, true);
                Gate::define('viewErrors', fn ($user = null): bool => $this->app->environment('local'));
            }
        });
    }

    private function routes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $path = trim((string) config('errors.path', 'errors'), '/');

        if ($path !== '') {
            Route::middleware([...array_values((array) config('errors.middleware', ['web'])), Authorize::class])
                ->prefix($path)
                ->name('errors.')
                ->group(function (): void {
                    Route::get('/', [IssuesController::class, 'index'])->name('index');
                    Route::get('/crons', [CronsController::class, 'index'])->name('crons');
                    Route::get('/{issue}', [IssuesController::class, 'show'])->whereNumber('issue')->name('show');
                    Route::post('/{issue}/status', [IssuesController::class, 'status'])->whereNumber('issue')->name('status');
                    Route::post('/{issue}/assign', [IssuesController::class, 'assign'])->whereNumber('issue')->name('assign');
                    Route::post('/{issue}/snooze', [IssuesController::class, 'snooze'])->whereNumber('issue')->name('snooze');
                    Route::post('/{issue}/comment', [IssuesController::class, 'comment'])->whereNumber('issue')->name('comment');
                    Route::post('/{issue}/merge', [IssuesController::class, 'merge'])->whereNumber('issue')->name('merge');
                    Route::post('/bulk', [IssuesController::class, 'bulk'])->name('bulk');
                });
        }

        if (config('errors.browser.enabled')) {
            Route::middleware(array_values((array) config('errors.browser.middleware', ['web'])))
                ->withoutMiddleware(self::CSRF)
                ->post(trim((string) config('errors.browser.path', 'errors/browser'), '/'), [BrowserController::class, 'store'])
                ->name('errors.browser');
        }

        if (config('errors.feedback.enabled')) {
            Route::middleware(array_values((array) config('errors.feedback.middleware', ['web'])))
                ->withoutMiddleware(self::CSRF)
                ->post(trim((string) config('errors.feedback.path', 'errors/feedback'), '/'), [FeedbackController::class, 'store'])
                ->name('errors.feedback');
        }

        if (config('errors.api.enabled')) {
            Route::middleware([...array_values((array) config('errors.api.middleware', ['api'])), ApiToken::class])
                ->prefix(trim((string) config('errors.api.path', 'api/errors'), '/'))
                ->name('errors.api.')
                ->group(function (): void {
                    Route::get('/', [ApiController::class, 'index'])->name('index');
                    Route::post('/{fingerprint}/{action}', [ApiController::class, 'status'])
                        ->where(['fingerprint' => '[0-9a-f]{64}', 'action' => 'resolve|ignore|reopen'])
                        ->name('status');
                });
        }
    }
}
