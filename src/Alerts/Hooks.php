<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Alerts;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Slack, Discord and a signed webhook of your own: where alerts go beside
 * mail, when their URL is set. Each is a single POST with a short timeout,
 * and a failure is one line in the log.
 *
 * @internal
 */
final class Hooks
{
    /** Discord's red, Slack-free. */
    private const COLOR = 0xD92D20;

    public function any(): bool
    {
        return $this->url('slack') !== null || $this->url('discord') !== null || $this->url('webhook') !== null;
    }

    /**
     * @param  array<string, mixed>  $payload  What your own webhook receives as JSON
     */
    public function send(string $title, string $text, ?string $url, array $payload): void
    {
        if (($slack = $this->url('slack')) !== null) {
            $this->post('Slack', $slack, [
                'text' => '*'.self::slack($title).'*'."\n".self::block(self::slack($text), 2900).($url === null ? '' : "\n<".$url.'|See the error>'),
                'unfurl_links' => false,
            ]);
        }

        if (($discord = $this->url('discord')) !== null) {
            $this->post('Discord', $discord, [
                'embeds' => [array_filter([
                    'title' => mb_strimwidth($title, 0, 250, '…'),
                    'description' => self::block($text, 3900),
                    'url' => $url,
                    'color' => self::COLOR,
                ], fn ($value): bool => $value !== null)],
                // Never @everyone, whatever the message says.
                'allowed_mentions' => ['parse' => []],
            ]);
        }

        if (($webhook = $this->url('webhook')) !== null) {
            $this->signed($webhook, $payload);
        }
    }

    /**
     * JSON, signed with errors.notifications.webhook_secret when set:
     * X-Errors-Signature is sha256= and the HMAC of "{timestamp}.{body}",
     * X-Errors-Timestamp the timestamp.
     *
     * @param  array<string, mixed>  $payload
     */
    private function signed(string $url, array $payload): void
    {
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $time = (string) time();
        $headers = ['X-Errors-Timestamp' => $time, 'X-Errors-Event' => (string) ($payload['kind'] ?? 'error')];
        $secret = config('errors.notifications.webhook_secret');

        if (is_string($secret) && $secret !== '') {
            $headers['X-Errors-Signature'] = 'sha256='.hash_hmac('sha256', $time.'.'.$body, $secret);
        }

        $this->post('the webhook', $url, $body, $headers);
    }

    /**
     * @param  array<string, mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    private function post(string $name, string $url, array|string $body, array $headers = []): void
    {
        try {
            $request = Http::timeout(4)->connectTimeout(2)->withHeaders($headers + ['User-Agent' => 'ruvelo/laravel-errors']);
            $response = is_string($body) ? $request->withBody($body, 'application/json')->post($url) : $request->post($url, $body);

            if ($response->failed()) {
                Log::warning("Ruvelo Errors could not send to {$name}", ['status' => $response->status()]);
            }
        } catch (Throwable $e) {
            Log::warning("Ruvelo Errors could not send to {$name}", ['reason' => mb_strimwidth($e->getMessage(), 0, 300, '…')]);
        }
    }

    private function url(string $channel): ?string
    {
        $url = config('errors.notifications.'.$channel);

        return is_string($url) && preg_match('~^https?://\S+$~', $url = trim($url)) === 1 ? $url : null;
    }

    /** Slack reads &, < and > as markup. */
    private static function slack(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /** The message as written: in a code block nothing in it can close. */
    private static function block(string $text, int $width): string
    {
        return "```\n".str_replace('```', "'''", mb_strimwidth($text, 0, $width, '…'))."\n```";
    }
}
