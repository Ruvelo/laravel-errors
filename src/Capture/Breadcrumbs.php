<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Capture;

/**
 * What happened just before an error: the last queries, log lines, HTTP
 * calls, queued jobs and mails of the request, job or command. A bounded
 * buffer, emptied at the start of each one.
 *
 * @phpstan-type Crumb array{t: float, category: string, message: string, level: string, data?: array<string, scalar|null>}
 */
final class Breadcrumbs
{
    /** @var list<array{at: float, category: string, message: string, level: string, data: array<string, scalar|null>}> */
    private array $crumbs = [];

    /** errors.breadcrumbs.max, read when the buffer starts afresh: add() runs for every query. */
    private ?int $max = null;

    /**
     * Cheap: a crumb is only cut to size here. Cleaning and redacting wait
     * for an error to keep it (snapshot()).
     *
     * @param  array<string, mixed>  $data  Scalars only are kept
     */
    public function add(string $category, string $message, array $data = [], string $level = 'info'): void
    {
        $this->max ??= config('errors.breadcrumbs.enabled', true) ? max(0, (int) config('errors.breadcrumbs.max', 40)) : 0;

        if ($this->max === 0) {
            return;
        }

        foreach ($data as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                unset($data[$key]);
            }
        }

        $this->crumbs[] = [
            'at' => microtime(true),
            'category' => substr($category, 0, 32),
            'message' => strlen($message) > 2016 ? substr($message, 0, 2016) : $message,
            'level' => $level,
            'data' => $data,
        ];

        if (count($this->crumbs) > $this->max) {
            array_shift($this->crumbs);
        }
    }

    public function reset(): void
    {
        $this->crumbs = [];
        $this->max = null;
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
                'category' => Text::clean($crumb['category'], 32),
                'message' => Text::clean($redactor->message(Text::clean($crumb['message'], 500)), 500),
                'level' => Text::clean($crumb['level'], 16),
            ];

            if ($crumb['data'] !== []) {
                $data = [];

                foreach (array_slice($crumb['data'], 0, 10, true) as $key => $value) {
                    $data[Text::clean((string) $key, 32)] = $redactor->isSecret((string) $key) ? Redactor::MASK : (is_string($value) ? Text::clean($redactor->message($value), 300) : $value);
                }

                $stored['data'] = $data;
            }

            return $stored;
        }, $this->crumbs);
    }
}
