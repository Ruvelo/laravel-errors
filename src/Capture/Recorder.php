<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;
use Ruvelo\Errors\Browser\Stack;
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

    /** The app whose termination will write what's waiting (an id: each Octane request has its own). */
    private ?int $deferredFor = null;

    /** A job or task just failed: the error reported next is its, and then it's over. */
    private bool $sourceEnding = false;

    private bool $atShutdown = false;

    /**
     * The error the current web request reported last, for its feedback form.
     *
     * @var array{0: int, 1: string, 2: string}|null Request id, fingerprint, path
     */
    private ?array $last = null;

    /** @var list<string> The artisan commands running, innermost last */
    private array $commands = [];

    /** The last command to finish: Laravel reports a command's uncaught exception after it says it finished. */
    private ?string $finished = null;

    private ?string $job = null;

    private ?string $task = null;

    private ?string $release = null;

    private bool $releaseRead = false;

    public function __construct(
        private readonly Application $base,
        private readonly Writer $writer,
        private readonly StackTrace $trace,
        private readonly Fingerprint $fingerprint,
        private readonly Breadcrumbs $breadcrumbs,
    ) {
        $this->seen = new \WeakMap;
    }

    /**
     * The container serving now: under Octane, the request's sandbox rather
     * than the application the recorder was made in.
     */
    private function app(): Application
    {
        $current = Container::getInstance();

        return $current instanceof Application ? $current : $this->base;
    }

    public function capture(Throwable $e): void
    {
        if ($this->recording || ! $this->enabled() || isset($this->seen[$e])) {
            return;
        }

        $this->seen[$e] = true;

        $this->recording = true;

        // Out of memory: PHP leaves almost nothing to record it with.
        if (str_starts_with($e->getMessage(), 'Allowed memory size of')) {
            @ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));
        }

        try {
            if ($this->ignores($e)) {
                return;
            }

            $report = $this->report($e);

            if ($this->sourceEnding) {
                $this->sourceEnding = false;
                $this->job = $this->task = null;
            }

            if (isset($this->pending[$report->fingerprint])) {
                $this->pending[$report->fingerprint]->count++;
            } else {
                $this->pending[$report->fingerprint] = $report;
            }

            $http = $this->httpRequest();
            $this->last = $http === null ? null : [spl_object_id($http), $report->fingerprint, '/'.ltrim($http->path(), '/')];

            $this->defers() ? $this->deferFlush() : $this->flushNow();
        } catch (Throwable $failure) {
            // Losing one error is better than adding one: say so, and go on.
            try {
                Log::warning('Ruvelo Errors could not record an error', [
                    'error' => $e::class,
                    'reason' => $failure::class.': '.mb_strimwidth($failure->getMessage(), 0, 300, '…'),
                ]);
            } catch (Throwable) {
                // Nowhere left to say it.
            }
        } finally {
            $this->recording = false;
        }
    }

    /**
     * For the error page's feedback form (errors.feedback): who saw the
     * error this request reported, sealed so only that error can be
     * written about, for a day.
     */
    public function lastEventToken(): ?string
    {
        $http = $this->httpRequest();

        if ($this->last === null || $http === null || $this->last[0] !== spl_object_id($http) || ! config('errors.feedback.enabled', false)) {
            return null;
        }

        try {
            return Crypt::encryptString((string) json_encode(['f' => $this->last[1], 'p' => $this->last[2], 'e' => Carbon::now()->addDay()->getTimestamp(), 'n' => bin2hex(random_bytes(8))]));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * An error a page's script sent (errors.browser): read like one of the
     * app's, with the page it happened on as its URL.
     *
     * @param  array{name: string, message: string, stack: string, page: string, file: ?string, line: ?int}  $error
     */
    public function browser(array $error, Request $request): void
    {
        if ($this->recording || ! $this->enabled()) {
            return;
        }

        $this->recording = true;

        try {
            $redactor = $this->redactor();
            $frames = Stack::frames($error['stack'], $request->getHost(), $error['file'], $error['line']);
            $frame = StackTrace::appFrame($frames);
            $name = preg_match('/^[A-Za-z_$][\w$]{0,63}$/', $error['name']) === 1 ? $error['name'] : 'Error';
            $message = mb_strimwidth($redactor->message(Text::clean($error['message'], 4000)), 0, 2000, '…');
            $page = parse_url($error['page']);
            $path = is_array($page) && isset($page['host']) && strcasecmp($page['host'], $request->getHost()) === 0 ? '/'.ltrim($page['path'] ?? '', '/') : null;
            $url = $path === null ? null : $request->getSchemeAndHttpHost().$path.(isset($page['query']) ? '?'.$page['query'] : '');
            $userId = $this->userId();
            $release = $this->release();
            $environment = mb_substr((string) $this->app()->environment(), 0, 64);
            $exception = 'Browser\\'.$name;

            $headers = [];

            foreach ((array) config('errors.request.headers', []) as $header) {
                if (is_string($header) && ($value = $request->headers->get($header)) !== null) {
                    $headers[strtolower($header)] = $redactor->isSecret($header) ? Redactor::MASK : Text::clean($value, 500);
                }
            }

            $tags = array_filter([
                'release' => $release,
                'environment' => $environment !== '' ? $environment : null,
                'url' => $path === null ? null : 'GET '.$path,
                'user' => $userId,
                ...$this->extra(fn () => UserAgent::describe($request->userAgent()), []),
            ], fn ($value): bool => $value !== null && $value !== '');

            $report = new Report(
                fingerprint: hash('sha256', 'browser|'.$name.'|'.($frame === null ? '' : Stack::stableFile($frame['file'])).'|'.Fingerprint::normalise($message)),
                exception: $exception,
                message: $message,
                file: $frame['file'] ?? ($frames[0]['file'] ?? null),
                line: $frame['line'] ?? ($frames[0]['line'] ?? null),
                occurrence: [
                    'exception' => $exception,
                    'message' => $message,
                    'trace' => $frames,
                    'request' => array_filter([
                        'method' => 'GET',
                        'url' => $url === null ? null : Text::clean($redactor->url($url), 2000),
                        'headers' => $headers === [] ? null : $headers,
                        'ip' => config('errors.request.ip') ? $request->ip() : null,
                    ], fn ($value): bool => $value !== null),
                    'context' => null,
                    'previous' => null,
                    'breadcrumbs' => null,
                    'user_id' => $userId,
                    'source' => 'browser'.($path === null ? '' : ' GET '.Text::clean($path, 480)),
                    'release' => $release,
                    'environment' => $environment,
                    'php' => PHP_VERSION,
                    'laravel' => $this->app()->version(),
                ],
                at: Carbon::now(),
                tags: array_map(fn ($value): string => Text::clean((string) $value, 200), $tags),
            );

            if (isset($this->pending[$report->fingerprint])) {
                $this->pending[$report->fingerprint]->count++;
            } else {
                $this->pending[$report->fingerprint] = $report;
            }

            $this->defers() ? $this->deferFlush() : $this->flushNow();
        } catch (Throwable $failure) {
            try {
                Log::warning('Ruvelo Errors could not record a browser error', ['reason' => $failure::class.': '.mb_strimwidth($failure->getMessage(), 0, 300, '…')]);
            } catch (Throwable) {
                // Nowhere left to say it.
            }
        } finally {
            $this->recording = false;
        }
    }

    /** The job or scheduled task running failed: the next error reported belongs to it. */
    public function sourceFailed(): void
    {
        $this->sourceEnding = true;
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

    /** The queued job being run, until the worker moves on: its name, and where and which attempt it is. */
    public function job(?string $job, ?string $connection = null, ?string $queue = null, ?int $attempt = null): void
    {
        if ($job === null) {
            $this->job = null;

            return;
        }

        $where = implode('/', array_filter([$connection, $queue], fn ($part): bool => $part !== null && $part !== ''));
        $details = array_filter([$where, $attempt !== null && $attempt > 1 ? 'attempt '.$attempt : null]);

        $this->job = 'job '.$job.($details === [] ? '' : ' ('.implode(', ', $details).')');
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
    /**
     * What an error is recorded with beyond its essentials (breadcrumbs,
     * tags, the body): if one can't be read, the error is kept without it.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @param  T  $otherwise
     * @return T
     */
    private function extra(Closure $read, mixed $otherwise): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return $otherwise;
        }
    }

    private function httpRequest(): ?Request
    {
        if (! $this->app()->bound('request')) {
            return null;
        }

        $request = $this->app()->make('request');

        if (! $request instanceof Request) {
            return null;
        }

        return ! $this->app()->runningInConsole() || ! $request->server->has('argv') ? $request : null;
    }

    private function deferFlush(): void
    {
        $app = $this->app();

        if ($this->deferredFor === spl_object_id($app)) {
            return;
        }

        $this->deferredFor = spl_object_id($app);

        $app->terminating(function (): void {
            $this->deferredFor = null;
            $this->last = null;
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
            $connection = $this->app()->make('db')->connection(is_string($name) && $name !== '' ? $name : null);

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

        $manager = $this->app()->bound('db.transactions') ? $this->app()->make('db.transactions') : null;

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
        $frames = $this->trace->frames($e);
        $frame = StackTrace::appFrame($frames);
        $message = mb_strimwidth($redactor->message(Text::clean(Fingerprint::message($e), 4000)), 0, 2000, '…');

        $request = $this->request($redactor);
        $userId = $this->userId();
        $release = $this->release();
        $environment = mb_substr((string) $this->app()->environment(), 0, 64);

        return new Report(
            fingerprint: $this->fingerprint->for($e, $frames),
            exception: Fingerprint::className($e),
            message: $message,
            file: $frame['file'] ?? Text::clean($this->relative($e->getFile()), 500),
            line: $frame === null ? $e->getLine() : ($frame['line'] ?: null),
            occurrence: [
                'exception' => Fingerprint::className($outer),
                'message' => $message,
                'trace' => $frames,
                'request' => $request,
                'context' => $this->context($redactor),
                'previous' => $this->previous($e, $redactor),
                'breadcrumbs' => $this->extra(fn () => $this->breadcrumbs->snapshot($redactor), null),
                'user_id' => $userId,
                'source' => $this->source(),
                'release' => $release,
                'environment' => $environment,
                'php' => PHP_VERSION,
                'laravel' => $this->app()->version(),
            ],
            at: Carbon::now(),
            tags: $this->extra(fn () => $this->tags($request, $userId, $release, $environment, $redactor), []),
        );
    }

    /**
     * What an error's occurrences are counted by, for its breakdowns and the
     * list's filters: release, environment, URL, browser, system, device,
     * user, and the Context keys named in errors.tags.
     *
     * @param  array<string, mixed>|null  $request
     * @return array<string, string>
     */
    private function tags(?array $request, ?string $userId, ?string $release, string $environment, Redactor $redactor): array
    {
        $http = $this->httpRequest();
        $route = $http?->route();
        $uri = is_object($route) && method_exists($route, 'uri') ? '/'.ltrim((string) $route->uri(), '/') : ($http === null ? null : '/'.ltrim($http->path(), '/'));

        $tags = [
            'release' => $release,
            'environment' => $environment !== '' ? $environment : null,
            'url' => $uri === null ? null : ($http?->method() ?? 'GET').' '.$uri,
            'user' => $userId,
        ];

        if ($http !== null) {
            $tags += UserAgent::describe($http->userAgent());
        }

        if (class_exists(Context::class)) {
            foreach ((array) config('errors.tags', []) as $key) {
                if (is_string($key) && ! $redactor->isSecret($key) && is_scalar($value = Context::get($key))) {
                    $tags[$key] = (string) (is_bool($value) ? var_export($value, true) : $value);
                }
            }
        }

        $clean = [];

        foreach ($tags as $key => $value) {
            if ($value !== null && $value !== '') {
                $clean[mb_substr((string) $key, 0, 32)] = Text::clean((string) $value, 200);
            }
        }

        return $clean;
    }

    /**
     * The exceptions this one was thrown because of, closest first: the
     * "Caused by" a wrapped error hides behind. A query error's driver
     * exception is left out: its message is the query error's, with the
     * bound values.
     *
     * @return list<array{exception: string, message: string, where: string}>|null
     */
    private function previous(Throwable $e, Redactor $redactor): ?array
    {
        $chain = [];

        for ($outer = $e, $inner = $e->getPrevious(); $inner !== null && count($chain) < 5; $outer = $inner, $inner = $inner->getPrevious()) {
            if ($outer instanceof QueryException && $inner instanceof PDOException) {
                continue;
            }

            $frame = $this->trace->firstAppFrame($inner);

            $chain[] = [
                'exception' => Fingerprint::className($inner),
                'message' => mb_strimwidth($redactor->message(Text::clean(Fingerprint::message($inner), 2000)), 0, 1000, '…'),
                'where' => Text::clean($frame === null
                    ? $this->relative($inner->getFile()).':'.$inner->getLine()
                    : $frame['file'].($frame['line'] ? ':'.$frame['line'] : ''), 500),
            ];
        }

        return $chain === [] ? null : $chain;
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
            'url' => Text::clean($redactor->url($this->pathRedacted($request, $redactor)), 2000),
            'route' => is_object($route) && method_exists($route, 'getName') ? ($route->getName() ?? (method_exists($route, 'uri') ? $route->uri() : null)) : null,
            'headers' => $headers === [] ? null : $headers,
            'ip' => config('errors.request.ip') ? $request->ip() : null,
            'body' => config('errors.request.body') ? $this->extra(fn () => $this->body($request, $redactor), null) : null,
        ], fn ($value): bool => $value !== null);
    }

    /**
     * The request's form or JSON fields, when errors.request.body is on:
     * secrets blanked, files by name, cut at 4 KB.
     *
     * @return array<string, mixed>|null
     */
    private function body(Request $request, Redactor $redactor): ?array
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }

        $fields = $request->isJson() ? (array) $request->json()->all() : $request->request->all();

        foreach ($request->allFiles() as $name => $file) {
            $fields[$name] = is_array($file) ? '[files]' : '[file: '.Text::clean($file->getClientOriginalName(), 120).']';
        }

        if ($fields === []) {
            return null;
        }

        $fields = $redactor->values($fields);

        if (strlen((string) json_encode($fields, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) > 4096) {
            return ['…' => 'Body left out: over 4 KB.', 'keys' => array_slice(array_map(strval(...), array_keys($fields)), 0, 50)];
        }

        return $fields;
    }

    /**
     * The URL with route parameters named like secrets blanked in its path:
     * /reset-password/{token}, /email/verify/{id}/{hash}.
     */
    private function pathRedacted(Request $request, Redactor $redactor): string
    {
        $url = $request->fullUrl();
        $route = $request->route();

        if (! is_object($route) || ! method_exists($route, 'parameters')) {
            return $url;
        }

        try {
            $parameters = (array) $route->parameters();
        } catch (Throwable) {
            return $url;
        }

        foreach ($parameters as $name => $value) {
            if ((is_string($value) || is_int($value)) && (string) $value !== '' && $redactor->isSecret((string) $name)) {
                $url = (string) preg_replace('#/'.preg_quote(rawurlencode((string) $value), '#').'(?=[/?\#]|$)#', '/'.Redactor::MASK, $url);
            }
        }

        return $url;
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
            if (! $this->app()->bound('auth')) {
                return null;
            }

            /** @var Factory $auth */
            $auth = $this->app()->make('auth');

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
        // A web request is the source of what fails in it, whatever ran in
        // this process before (a long-lived worker serves many).
        $request = $this->httpRequest();

        if ($request !== null) {
            return Text::clean($request->method().' /'.ltrim($request->path(), '/'), 500);
        }

        $source = $this->task ?? $this->job ?? ($this->commands === [] ? $this->finished : $this->commands[array_key_last($this->commands)]);

        return $source === null ? null : Text::clean($source, 500);
    }

    /** The release errors are tagged with now: errors.release, or the git commit. */
    public function release(): ?string
    {
        $configured = config('errors.release');

        if (is_string($configured) && $configured !== '') {
            return mb_substr($configured, 0, 64);
        }

        if (! $this->releaseRead) {
            $this->releaseRead = true;
            $this->release = GitRelease::read($this->app()->basePath());
        }

        return $this->release;
    }

    private function relative(string $file): string
    {
        $root = rtrim(str_replace('\\', '/', $this->app()->basePath()), '/').'/';
        $file = str_replace('\\', '/', $file);

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }
}
