<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\View\ViewException;
use Ruvelo\Errors\Contracts\Fingerprinted;
use Throwable;

/**
 * Which errors are the same error.
 *
 * The exception's class plus the first frame of the app's own code, by file
 * and function, not line: an edit above it doesn't make it a new error.
 * Errors that never pass through the app's code (a scheduled command
 * that failed in its own process, a driver that can't connect) are told
 * apart by their message, with numbers, ids and quoted values taken out.
 */
final class Fingerprint
{
    /** @var (Closure(Throwable): ?string)|null */
    private static ?Closure $using = null;

    public function __construct(private readonly StackTrace $trace) {}

    /**
     * @param  (Closure(Throwable): ?string)|null  $callback  A string groups the error under it; null uses the default.
     */
    public static function using(?Closure $callback): void
    {
        self::$using = $callback;
    }

    /**
     * @param  list<array{file: string, line: int, function: string, app: bool}>|null  $frames  The exception's frames, when already read
     */
    public function for(Throwable $e, ?array $frames = null): string
    {
        $e = self::unwrap($e);

        $custom = $e instanceof Fingerprinted ? $e->fingerprint() : null;
        $custom ??= self::$using === null ? null : (self::$using)($e);

        if (is_string($custom) && $custom !== '') {
            return hash('sha256', 'custom|'.$custom);
        }

        $frame = $frames === null ? $this->trace->firstAppFrame($e) : StackTrace::appFrame($frames);

        if ($frame !== null) {
            return hash('sha256', self::className($e).'|'.$frame['file'].'|'.self::stableFunction($frame['function']));
        }

        return hash('sha256', self::className($e).'|'.self::normalise(self::message($e)));
    }

    /**
     * The exception's class as it can be stored: an anonymous class's name
     * holds a NUL byte and the path of its file.
     */
    public static function className(Throwable $e): string
    {
        $class = $e::class;

        if (str_contains($class, "\0")) {
            $class = strstr($class, "\0", true) ?: 'class@anonymous';
        }

        return Text::clean($class, 255);
    }

    /**
     * The message to store and group by. A query's error is the database's
     * own message and the SQL with its placeholders: Laravel's message has
     * the bound values written in (emails, password hashes, tokens).
     */
    public static function message(Throwable $e): string
    {
        if (! $e instanceof QueryException) {
            return $e->getMessage();
        }

        $driver = $e->getPrevious()?->getMessage() ?? (string) preg_replace('/\s*\(Connection: .*$/s', '', $e->getMessage());

        // Values the database repeats in its own message.
        $driver = (string) preg_replace([
            "/(Duplicate entry )'.*?'( for key)/s",               // MySQL, MariaDB
            '/(Key \(.*?\)=\().*?(\) already exists)/s',           // PostgreSQL
            "/(Incorrect \w+ value: )'.*?'/s",                      // MySQL strict mode
            '/(invalid input syntax for type \w+: )".*?"/s',         // PostgreSQL
        ], ['$1\''.Redactor::MASK.'\'$2', '$1'.Redactor::MASK.'$2', '$1\''.Redactor::MASK.'\'', '$1"'.Redactor::MASK.'"'], $driver);

        return $driver.' (SQL: '.$e->getSql().')';
    }

    /**
     * The exception to group and show: a view error is the error inside it.
     */
    public static function unwrap(Throwable $e): Throwable
    {
        for ($depth = 0; $depth < 5 && $e instanceof ViewException && $e->getPrevious() !== null; $depth++) {
            $e = $e->getPrevious();
        }

        return $e;
    }

    public static function normalise(string $message): string
    {
        $message = mb_substr($message, 0, 500);

        return (string) preg_replace([
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', // uuids
            '/\b[0-9a-f]{16,}\b/i',                                              // hashes, tokens
            '/\d+(\.\d+)?/',                                                     // numbers
            "/'[^']{0,200}'|\"[^\"]{0,200}\"/",                                  // quoted values
        ], ['<uuid>', '<hash>', '<n>', '<value>'], $message);
    }

    /**
     * Closures are named after their line: {closure:App\Foo::bar():42}.
     */
    private static function stableFunction(string $function): string
    {
        return (string) preg_replace('/\{closure:(.*?):\d+\}/', '{closure:$1}', $function);
    }
}
