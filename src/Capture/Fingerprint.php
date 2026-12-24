<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

use Closure;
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

    public function for(Throwable $e): string
    {
        $e = self::unwrap($e);

        $custom = $e instanceof Fingerprinted ? $e->fingerprint() : null;
        $custom ??= self::$using === null ? null : (self::$using)($e);

        if (is_string($custom) && $custom !== '') {
            return hash('sha256', 'custom|'.$custom);
        }

        $frame = $this->trace->firstAppFrame($e);

        if ($frame !== null) {
            return hash('sha256', $e::class.'|'.$frame['file'].'|'.self::stableFunction($frame['function']));
        }

        return hash('sha256', $e::class.'|'.self::normalise($e->getMessage()));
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
