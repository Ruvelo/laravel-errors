<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Ruvelo\Errors\Writer;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

/**
 * Turns a reported exception into a Report and holds it until it can be
 * written: after the response in a web request, at once in the console.
 *
 * Recording never throws and never records its own failures: a broken
 * recorder must not turn one error into two, or into a loop.
 *
 * @internal
 */
final class Recorder
{
    /** Ordinary outcomes of a public app, not faults. */
    private const IGNORE = [
        AuthenticationException::class,
        AuthorizationException::class,
        ValidationException::class,
        TokenMismatchException::class,
        ModelNotFoundException::class,
        ThrottleRequestsException::class,
        HttpResponseException::class,
        NotFoundHttpException::class,
        RouteNotFoundException::class,
    ];

    private const CONTEXT_BYTES = 16384;

    /** @var array<string, Report> Fingerprint => report waiting to be written */
    private array $pending = [];

    private bool $recording = false;

    /**
     * Exceptions already captured. One exception can be reported twice:
     * the console wraps Laravel's handler in Collision's, and apps call
     * report() on what they then rethrow.
     *
     * @var \WeakMap<Throwable, true>
     */
    private \WeakMap $seen;

    private bool $deferring = false;

    private bool $atShutdown = false;

    /** @var list<string> The artisan commands running, innermost last */
    private array $commands = [];

    /** The last command to finish: Laravel reports a command's uncaught exception after it says it finished. */
    private ?string $finished = null;

    private ?string $job = null;

    private ?string $task = null;

    private ?string $release = null;

    private bool $releaseRead = false;

    public function __construct(
        private readonly Application $app,
        private readonly Writer $writer,
        private readonly StackTrace $trace,
        private readonly Fingerprint $fingerprint,
    ) {
        $this->seen = new \WeakMap;
    }

    public function capture(Throwable $e): void
    {
        if ($this->recording || ! $this->enabled() || isset($this->seen[$e])) {
            return;
        }

        $this->seen[$e] = true;

        $this->recording = true;

        try {
            if ($this->ignores($e)) {
                return;
            }

            $report = $this->report($e);

            if (isset($this->pending[$report->fingerprint])) {
                $this->pending[$report->fingerprint]->count++;
            } else {
                $this->pending[$report->fingerprint] = $report;
            }

            $this->defers() ? $this->deferFlush() : $this->flushNow();
        } catch (Throwable) {
            // Losing one error is better than adding one.
        } finally {
            $this->recording = false;
        }
    }

    /** Writes what's waiting. Safe to call at any time, any number of times. */
    public function flush(): void
    {
        if ($this->recording) {
            return;
        }

        $this->recording = true;

        try {
            $this->flushNow();
        } finally {
            $this->recording = false;
        }
    }

    public function commandStarting(string $command): void
    {
        $this->commands[] = 'artisan '.$command;
    }

    public function commandFinished(): void
    {
        $this->finished = array_pop($this->commands) ?? $this->finished;
    }

    /** The queued job being run, until the worker moves on. */
    public function job(?string $job): void
    {
        $this->job = $job === null ? null : 'job '.$job;
    }

    /** The scheduled task being run, until it finishes. */
    public function task(?string $task): void
    {
        $this->task = $task === null ? null : 'schedule '.$task;
    }

    public function ignores(Throwable $e): bool
    {
        $ignore = array_merge(self::IGNORE, array_values(array_filter((array) config('errors.ignore', []), is_string(...))));

        foreach ($ignore as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500;
    }

    /** A database transaction on the errors' connection has just ended. */
    public function transactionEnded(): void
    {
        if ($this->pending !== [] && ! $this->recording && ! $this->inTransaction()) {
            $this->flush();
        }
    }

    private function flushNow(): void
    {
        if ($this->pending === []) {
            return;
        }

        // Written inside the app's transaction, the error would go if that
        // rolled back (and on PostgreSQL can't be written once it failed):
        // it waits for the transaction to end instead.
        if ($this->inTransaction()) {
            $this->flushAtShutdown();

            return;
        }

        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $report) {
            try {
                $this->writer->write($report);
            } catch (Throwable) {
                // Already reported to the log by the writer, if it could.
            }
        }
    }

    private function enabled(): bool
    {
        return (bool) config('errors.enabled', true);
    }

    /**
     * A web request writes after its response is sent, so recording costs
     * the visitor nothing; a fatal error that ends PHP still gets written,
     * from the shutdown handler.
     */
    private function defers(): bool
    {
        return $this->httpRequest() !== null;
    }

    /**
     * The web request being handled, if any. The console has a request too
     * (for URLs); it's told apart by the argv PHP gives command lines.
     */
    private function httpRequest(): ?Request
    {
        if (! $this->app->bound('request')) {
            return null;
        }

        $request = $this->app->make('request');

        if (! $request instanceof Request) {
            return null;
        }

        return ! $this->app->runningInConsole() || ! $request->server->has('argv') ? $request : null;
    }

    private function deferFlush(): void
    {
        if ($this->deferring) {
            return;
        }

        $this->deferring = true;

        $this->app->terminating(function (): void {
            $this->deferring = false;
            $this->flush();
        });

        $this->flushAtShutdown();
    }

    /**
     * The last chance to write: when PHP ends (after a fatal error too).
     * A transaction still open then can't be committed any more, and would
     * be rolled back as the connection closes: it's rolled back first, so
     * the error is written rather than lost with it.
     */
    private function flushAtShutdown(): void
    {
        if ($this->atShutdown) {
            return;
        }

        $this->atShutdown = true;

        register_shutdown_function(function (): void {
            if ($this->pending === [] || $this->recording) {
                return;
            }

            $this->recording = true;

            try {
                if ($this->inTransaction()) {
                    $this->connection()?->rollBack(0);
                }

                $pending = $this->pending;
                $this->pending = [];

                foreach ($pending as $report) {
                    $this->writer->write($report);
                }
            } catch (Throwable) {
                // Nothing more can be done this late.
            } finally {
                $this->recording = false;
            }
        });
    }

    private function connection(): ?Connection
    {
        try {
            $name = config('errors.connection');
            $connection = $this->app->make('db')->connection(is_string($name) && $name !== '' ? $name : null);

            return $connection instanceof Connection ? $connection : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether the app has a transaction open on the errors' connection. The
     * one a test wraps itself in (RefreshDatabase) doesn't count.
     */
    private function inTransaction(): bool
    {
        $connection = $this->connection();

        if ($connection === null || $connection->transactionLevel() === 0) {
            return false;
        }

        $manager = $this->app->bound('db.transactions') ? $this->app->make('db.transactions') : null;

        if (! $manager instanceof DatabaseTransactionsManager) {
            return true;
        }

        $name = $connection->getName();

        return $manager->callbackApplicableTransactions()
            ->contains(fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $name);
    }

    private function report(Throwable $outer): Report
    {
        $e = Fingerprint::unwrap($outer);
        $redactor = $this->redactor();
        $frame = $this->trace->firstAppFrame($e);
        $message = mb_strimwidth($redactor->message(Text::clean($e->getMessage(), 4000)), 0, 2000, '…');

        return new Report(
            fingerprint: $this->fingerprint->for($e),
            exception: $e::class,
            message: $message,
            file: $frame['file'] ?? Text::clean($this->relative($e->getFile()), 500),
            line: $frame === null ? $e->getLine() : ($frame['line'] ?: null),
            occurrence: [
                'exception' => $outer::class,
                'message' => $message,
                'trace' => $this->trace->frames($e),
                'request' => $this->request($redactor),
                'context' => $this->context($redactor),
                'user_id' => $this->userId(),
                'source' => $this->source(),
                'release' => $this->release(),
                'environment' => mb_substr((string) $this->app->environment(), 0, 64),
                'php' => PHP_VERSION,
                'laravel' => $this->app->version(),
            ],
            at: Carbon::now(),
        );
    }

    private function redactor(): Redactor
    {
        return new Redactor(array_values(array_filter((array) config('errors.redact', []), is_string(...))));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function request(Redactor $redactor): ?array
    {
        $request = $this->httpRequest();

        if ($request === null) {
            return null;
        }

        $headers = [];

        foreach ((array) config('errors.request.headers', []) as $name) {
            if (is_string($name) && ($value = $request->headers->get($name)) !== null) {
                $headers[strtolower($name)] = $redactor->isSecret($name) ? Redactor::MASK : Text::clean($value, 500);
            }
        }

        $route = $request->route();

        return array_filter([
            'method' => $request->method(),
            'url' => Text::clean($redactor->url($request->fullUrl()), 2000),
            'route' => is_object($route) && method_exists($route, 'getName') ? ($route->getName() ?? (method_exists($route, 'uri') ? $route->uri() : null)) : null,
            'headers' => $headers === [] ? null : $headers,
            'ip' => config('errors.request.ip') ? $request->ip() : null,
        ], fn ($value): bool => $value !== null);
    }

    /**
     * Laravel's Context: what the app chose to attach to everything.
     *
     * @return array<string, mixed>|null
     */
    private function context(Redactor $redactor): ?array
    {
        if (! class_exists(Context::class)) {
            return null;
        }

        $values = Context::all();

        if ($values === []) {
            return null;
        }

        $values = $redactor->values($values);

        // Kept within reason: the occurrence is stored up to 20 times an error.
        if (strlen((string) json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) > self::CONTEXT_BYTES) {
            return ['…' => 'Context left out: over '.(self::CONTEXT_BYTES / 1024).' KB.', 'keys' => array_slice(array_map(strval(...), array_keys($values)), 0, 50)];
        }

        return $values;
    }

    private function userId(): ?string
    {
        try {
            if (! $this->app->bound('auth')) {
                return null;
            }

            /** @var Factory $auth */
            $auth = $this->app->make('auth');

            // Only a user already loaded: reading one from the database here
            // could be the very thing that's failing.
            $guard = $auth->guard();

            if (method_exists($guard, 'hasUser') && ! $guard->hasUser()) {
                return null;
            }

            $id = $guard->id();

            return is_scalar($id) ? mb_substr((string) $id, 0, 64) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function source(): ?string
    {
        $source = $this->task ?? $this->job ?? ($this->commands === [] ? $this->finished : $this->commands[array_key_last($this->commands)]);

        if ($source !== null) {
            return Text::clean($source, 500);
        }

        $request = $this->httpRequest();

        return $request !== null ? Text::clean($request->method().' /'.ltrim($request->path(), '/'), 500) : null;
    }

    private function release(): ?string
    {
        $configured = config('errors.release');

        if (is_string($configured) && $configured !== '') {
            return mb_substr($configured, 0, 64);
        }

        if (! $this->releaseRead) {
            $this->releaseRead = true;
            $this->release = GitRelease::read($this->app->basePath());
        }

        return $this->release;
    }

    private function relative(string $file): string
    {
        $root = rtrim(str_replace('\\', '/', $this->app->basePath()), '/').'/';
        $file = str_replace('\\', '/', $file);

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }
}
