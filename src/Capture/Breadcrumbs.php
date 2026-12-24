<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

/**
 * What happened just before an error: the last queries, log lines, HTTP
 * calls, queued jobs and mails of the request, job or command. A bounded
 * buffer, emptied at the start of each one.
 *
 * @phpstan-type Crumb array{t: float, category: string, message: string, level: string, data?: array<string, scalar|null>}
 *
 * @internal
 */
final class Breadcrumbs
{
    /** @var list<array{at: float, category: string, message: string, level: string, data: array<string, scalar|null>}> */
    private array $crumbs = [];

    /**
     * @param  array<string, mixed>  $data  Scalars only are kept
     */
    public function add(string $category, string $message, array $data = [], string $level = 'info'): void
    {
        $max = (int) config('errors.breadcrumbs.max', 40);

        if ($max <= 0 || ! config('errors.breadcrumbs.enabled', true)) {
            return;
        }

        $this->crumbs[] = [
            'at' => microtime(true),
            'category' => mb_substr($category, 0, 32),
            'message' => Text::clean($message, 500),
            'level' => $level,
            'data' => array_filter($data, fn ($value): bool => is_scalar($value) || $value === null),
        ];

        if (count($this->crumbs) > $max) {
            array_splice($this->crumbs, 0, count($this->crumbs) - $max);
        }
    }

    public function reset(): void
    {
        $this->crumbs = [];
    }

    /**
     * The crumbs as stored with an occurrence, oldest first, each with how
     * long before the error it happened (t, in milliseconds), redacted.
     *
     * @return list<Crumb>|null
     */
    public function snapshot(Redactor $redactor): ?array
    {
        if ($this->crumbs === [] || ! config('errors.breadcrumbs.enabled', true)) {
            return null;
        }

        $now = microtime(true);

        return array_map(function (array $crumb) use ($now, $redactor): array {
            $stored = [
                't' => round(($crumb['at'] - $now) * 1000, 1),
                'category' => $crumb['category'],
                'message' => $redactor->message($crumb['message']),
                'level' => $crumb['level'],
            ];

            if ($crumb['data'] !== []) {
                $data = [];

                foreach ($crumb['data'] as $key => $value) {
                    $data[$key] = $redactor->isSecret((string) $key) ? Redactor::MASK : (is_string($value) ? Text::clean($redactor->message($value), 300) : $value);
                }

                $stored['data'] = $data;
            }

            return $stored;
        }, $this->crumbs);
    }
}
