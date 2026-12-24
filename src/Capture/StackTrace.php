<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

use Throwable;

/**
 * An exception's frames, top first: where it was thrown, then each caller.
 * Each frame says whether it's the app's own code, and the app's frames
 * carry a few lines of source.
 *
 * Paths are relative to the app's root. A frame in a compiled Blade view
 * points at the .blade.php file it came from.
 *
 * @phpstan-type Frame array{file: string, line: int, function: string, app: bool, code?: array<int, string>}
 */
final class StackTrace
{
    private const MAX_FRAMES = 60;

    private const CODE_FRAMES = 8;

    private const CODE_LINES = 5;

    /** @var array<string, string|null> Compiled view => its .blade.php */
    private static array $views = [];

    /** @var list<string>|null */
    private ?array $roots = null;

    public function __construct(private readonly string $basePath) {}

    /**
     * @return list<Frame>
     */
    public function frames(Throwable $e, bool $withCode = true): array
    {
        $trace = $e->getTrace();
        $frames = [];

        // Frame 0 is the throw site, in the function trace[0] names; frame
        // i is the line in trace[i-1] that called trace[i]'s function.
        $file = $e->getFile();
        $line = $e->getLine();

        for ($i = 0; $i <= count($trace) && count($frames) < self::MAX_FRAMES; $i++) {
            $call = $trace[$i] ?? null;

            if ($file !== '') {
                $frames[] = $this->frame($file, $line, $call === null ? '' : self::function($call));
            }

            $file = isset($call['file']) && is_string($call['file']) ? $call['file'] : '';
            $line = isset($call['line']) && is_int($call['line']) ? $call['line'] : 0;
        }

        if ($withCode) {
            $left = self::CODE_FRAMES;

            foreach ($frames as $index => $frame) {
                if ($left > 0 && $frame['app'] && ($code = $this->code($frame['file'], $frame['line'])) !== []) {
                    $frames[$index]['code'] = $code;
                    $left--;
                }
            }
        }

        return $frames;
    }

    /**
     * @return Frame|null The first frame in the app's own code.
     */
    public function firstAppFrame(Throwable $e): ?array
    {
        return self::appFrame($this->frames($e, false));
    }

    /**
     * The first frame of the app's own code that did something: a
     * middleware that only passed the request on (`return $next($request)`)
     * isn't where an error in the framework or a package happened.
     *
     * @param  list<Frame>  $frames
     * @return Frame|null
     */
    public static function appFrame(array $frames): ?array
    {
        foreach ($frames as $index => $frame) {
            if (! $frame['app']) {
                continue;
            }

            $callee = $index > 0 ? $frames[$index - 1]['function'] : '';

            if (str_starts_with($callee, 'Illuminate\\Pipeline\\Pipeline->') && str_contains($callee, '{closure')) {
                continue;
            }

            return $frame;
        }

        return null;
    }

    /**
     * @return Frame
     */
    private function frame(string $file, int $line, string $function): array
    {
        [$file, $line] = $this->source($file, $line);
        $relative = $this->relative($file);

        return [
            'file' => Text::clean($relative, 500),
            'line' => $line,
            'function' => Text::clean($this->relativeFunction($function), 500),
            'app' => $this->isApp($file, $relative),
        ];
    }

    private function isApp(string $absolute, string $relative): bool
    {
        if ($relative === $absolute || str_contains($relative, "eval()'d code")) {
            return false; // outside the app's root, or code with no file
        }

        return ! str_starts_with($relative, 'vendor/')
            && ! str_starts_with($relative, 'storage/framework/')
            && ! str_starts_with($relative, 'bootstrap/cache/')
            && $relative !== 'artisan'
            && $relative !== 'public/index.php';
    }

    /**
     * A compiled view's frame, as the Blade file and line it came from.
     *
     * @return array{string, int}
     */
    private function source(string $file, int $line): array
    {
        $normalised = str_replace('\\', '/', $file);

        if (! str_contains($normalised, '/storage/framework/views/')) {
            return [$file, $line];
        }

        $blade = self::$views[$file] ??= $this->bladeFor($file);

        return $blade === null ? [$file, $line] : [$blade, 0];
    }

    private function bladeFor(string $compiled): ?string
    {
        $handle = @fopen($compiled, 'r');

        if ($handle === false) {
            return null;
        }

        try {
            $size = (int) (fstat($handle)['size'] ?? 0);
            fseek($handle, max(0, $size - 1024));
            $tail = (string) fread($handle, 1024);
        } finally {
            fclose($handle);
        }

        return preg_match('/\/\*\*PATH (.+?) ENDPATH\*\*\//', $tail, $matches) ? $matches[1] : null;
    }

    private function relative(string $file): string
    {
        $file = str_replace('\\', '/', $file);

        foreach ($this->roots() as $root) {
            if (str_starts_with($file, $root)) {
                return substr($file, strlen($root));
            }
        }

        return $file;
    }

    /**
     * PHP 8.4 names a closure after its file: {closure:/var/www/releases/42/routes/web.php:12}.
     * Relative to the app's root, it stays the same error across deploys.
     */
    private function relativeFunction(string $function): string
    {
        return str_contains($function, '{closure:') ? str_replace($this->roots(), '', $function) : $function;
    }

    /**
     * The app's root as given, and as the filesystem resolves it: PHP names
     * files by their real path, which a symlinked root doesn't match.
     *
     * @return list<string>
     */
    private function roots(): array
    {
        if ($this->roots === null) {
            $given = rtrim(str_replace('\\', '/', $this->basePath), '/').'/';
            $real = realpath($this->basePath);
            $real = $real === false ? $given : rtrim(str_replace('\\', '/', $real), '/').'/';

            $this->roots = array_values(array_unique([$given, $real]));
        }

        return $this->roots;
    }

    /**
     * @return array<int, string> Line number => line
     */
    private function code(string $relative, int $line): array
    {
        $file = rtrim($this->basePath, '/').'/'.$relative;

        if ($line < 1 || ! is_file($file) || ! is_readable($file) || filesize($file) > 2_000_000) {
            return [];
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            return [];
        }

        $code = [];

        for ($n = max(1, $line - self::CODE_LINES); $n <= min(count($lines), $line + self::CODE_LINES); $n++) {
            $code[$n] = Text::clean($lines[$n - 1], 300);
        }

        return $code;
    }

    /**
     * @param  array<string, mixed>  $call
     */
    private static function function(array $call): string
    {
        $function = isset($call['function']) && is_string($call['function']) ? $call['function'] : '';
        $class = isset($call['class']) && is_string($call['class']) ? $call['class'] : '';

        if ($class === '') {
            return $function;
        }

        // An anonymous class's name holds a NUL and its file path.
        if (str_contains($class, "\0")) {
            $class = strstr($class, "\0", true) ?: 'class@anonymous';
        }

        return $class.(isset($call['type']) && is_string($call['type']) ? $call['type'] : '::').$function;
    }
}
