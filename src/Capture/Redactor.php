<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

/**
 * Blanks anything that looks like a secret before it's stored.
 */
final class Redactor
{
    public const MASK = '[redacted]';

    /** @param  list<string>  $words */
    public function __construct(private readonly array $words) {}

    /**
     * A word of five letters or more matches anywhere in the key
     * (`user_password`, `X-Session-Id`, `accesstoken`); a shorter one only
     * as a whole word of it (`api_key` and `apiKey`, but not `monkey`;
     * `pin` but not `shipping`).
     */
    public function isSecret(string|int $key): bool
    {
        $key = (string) $key;
        $flat = strtolower($key);
        $words = preg_split('/[^a-z0-9]+/', strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key))) ?: [];

        foreach ($this->words as $word) {
            $word = strtolower($word);

            if ($word === '') {
                continue;
            }

            if (strlen($word) >= 5 ? str_contains($flat, $word) : in_array($word, $words, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    public function values(array $values, int $depth = 0): array
    {
        $clean = [];

        foreach ($values as $key => $value) {
            $key = is_string($key) ? Text::clean($key, 200) : $key;

            if ($this->isSecret($key)) {
                $clean[$key] = self::MASK;
            } elseif (is_array($value)) {
                $clean[$key] = $depth >= 4 ? '[…]' : $this->values($value, $depth + 1);
            } elseif (is_string($value)) {
                $clean[$key] = Text::clean($value, 1000);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            } elseif ($value instanceof \BackedEnum) {
                $clean[$key] = $value->value;
            } elseif ($value instanceof \Stringable) {
                $clean[$key] = Text::clean((string) $value, 1000);
            } else {
                $clean[$key] = get_debug_type($value);
            }
        }

        return $clean;
    }

    public function url(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);

        if (! is_string($query) || $query === '') {
            return $url;
        }

        $parts = [];

        foreach (explode('&', $query) as $pair) {
            [$name] = explode('=', $pair, 2);

            $parts[] = $this->isSecret(urldecode($name)) ? $name.'='.self::MASK : $pair;
        }

        return str_replace('?'.$query, '?'.implode('&', $parts), $url);
    }

    /**
     * Credentials written into a message: a bearer token, a URL's password,
     * key=value pairs named like secrets.
     */
    public function message(string $message): string
    {
        $message = (string) preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 '.self::MASK, $message);
        $message = (string) preg_replace('#(\w+://[^:/\s@]+):[^@\s/]+@#', '$1:'.self::MASK.'@', $message);

        return (string) preg_replace_callback('/\b([A-Za-z_][\w-]*)=([^\s&,;]+)/', fn (array $m): string => $this->isSecret($m[1]) ? $m[1].'='.self::MASK : $m[0], $message);
    }
}
