<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

/**
 * Text fit to store: valid UTF-8 (a message can carry any bytes, and
 * neither JSON nor a utf8mb4 column takes invalid ones) and of bounded
 * length.
 *
 * @internal
 */
final class Text
{
    public static function clean(string $text, int $width): string
    {
        // A multi-megabyte message (a dumped response body) is cut first:
        // only its start can be kept, and cleaning all of it costs.
        if (strlen($text) > $width * 4 + 16) {
            $text = substr($text, 0, $width * 4 + 16);
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        // Control characters other than tab and newlines show as nothing useful.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        return mb_strimwidth($text, 0, $width, '…', 'UTF-8');
    }
}
