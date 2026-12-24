<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Ruvelo\Errors\Capture\Fingerprint;
use Ruvelo\Errors\Capture\Recorder;
use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\Http\Controllers\ApiController;
use Ruvelo\Errors\Http\Controllers\IssuesController;
use Ruvelo\Errors\Http\Middleware\ApiToken;
use Ruvelo\Errors\Http\Middleware\Authorize;
use Throwable;

class ErrorsServiceProvider extends ServiceProvider
{
    /** Bound when the app hasn't defined viewErrors and the package's local-only gate stands in. */
    public const DEFAULT_GATE = 'ruvelo-errors.default-gate';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/errors.php', 'errors');

        $this->app->singleton(StackTrace::class, fn ($app) => new StackTrace($app->basePath()));
        $this->app->singleton(Fingerprint::class);
        $this->app->singleton(Notifier::class);
        $this->app->singleton(Writer::class, fn ($app) => new Writer($app['cache']->store(), $app['events'], $app->make(Notifier::class)));
        $this->app->singleton(Recorder::class);
        $this->app->singleton(Errors::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'ruvelo-errors');

        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (Throwable $e): void {
                    $this->app->make(Recorder::class)->capture($e);
                });
            }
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
            ]);

            $this->publishes([__DIR__.'/../config/errors.php' => $this->app->configPath('errors.php')], 'errors-config');
            $this->publishes([__DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/ruvelo-errors')], 'errors-views');

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                if (config('errors.prune.schedule', true)) {
                    $schedule->command('errors:prune')->daily()->name('errors:prune')->withoutOverlapping()->onOneServer();
                }
            });
        }
    }

    /** What was running when an error happened: a command, a job, a scheduled task. */
    private function listen(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $recorder = fn (): Recorder => $this->app->make(Recorder::class);

        $events->listen(CommandStarting::class, fn (CommandStarting $event) => $recorder()->commandStarting((string) $event->command));
        $events->listen(CommandFinished::class, fn () => $recorder()->commandFinished());

        // A failing job is reported after JobFailed, so the job is only
        // forgotten when it succeeded or the worker moves on.
        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $recorder()->job($event->job->resolveName()));
        $events->listen([JobProcessed::class, Looping::class], fn () => $recorder()->job(null));

        // Likewise, a failing task is reported after ScheduledTaskFailed.
        $events->listen(ScheduledTaskStarting::class, fn (ScheduledTaskStarting $event) => $recorder()->task($event->task->getSummaryForDisplay()));
        $events->listen([ScheduledTaskFinished::class, ScheduledTaskSkipped::class], fn () => $recorder()->task(null));

        // Laravel reports a failed job's or task's exception after saying it
        // failed: the next error is still theirs, and then they're over.
        $events->listen([JobExceptionOccurred::class, JobFailed::class, ScheduledTaskFailed::class], fn () => $recorder()->sourceFailed());

        // An error recorded inside a database transaction waits for it to end,
        // so a rollback can't take the error with it.
        $events->listen([TransactionCommitted::class, TransactionRolledBack::class], function (): void {
            if ($this->app->resolved(Recorder::class)) {
                $this->app->make(Recorder::class)->transactionEnded();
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
                    Route::get('/{issue}', [IssuesController::class, 'show'])->whereNumber('issue')->name('show');
                    Route::post('/{issue}/status', [IssuesController::class, 'status'])->whereNumber('issue')->name('status');
                });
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
