<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void record(\Throwable $e)
 * @method static void breadcrumb(string $category, string $message, array<string, mixed> $data = [], string $level = 'info')
 * @method static void flush()
 * @method static string|null lastEventToken()
 * @method static void notifyUsing(\Closure $callback)
 * @method static void fingerprintUsing(?\Closure $callback)
 * @method static \Ruvelo\Errors\Models\Issue|null find(int|string $issue)
 * @method static \Ruvelo\Errors\Models\Issue resolve(\Ruvelo\Errors\Models\Issue $issue, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Issue resolveInNextRelease(\Ruvelo\Errors\Models\Issue $issue, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Issue ignore(\Ruvelo\Errors\Models\Issue $issue, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Issue reopen(\Ruvelo\Errors\Models\Issue $issue, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Issue status(\Ruvelo\Errors\Models\Issue $issue, string $status, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Issue assign(\Ruvelo\Errors\Models\Issue $issue, ?object $user, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Issue snooze(\Ruvelo\Errors\Models\Issue $issue, ?\Illuminate\Support\Carbon $until = null, ?int $times = null, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Activity|null comment(\Ruvelo\Errors\Models\Issue $issue, string $body, ?object $by = null)
 * @method static \Ruvelo\Errors\Models\Issue merge(\Ruvelo\Errors\Models\Issue $into, \Ruvelo\Errors\Models\Issue ...$others)
 * @method static list<array{fingerprint: string, exception: string, message: string, where: string, occurrences: int, users: int, first_seen: string|null, last_seen: string|null, status: string, regressed: bool, snoozed: bool, assigned: string|null, url: string|null}> feed(int $limit = 200, ?string $status = null)
 * @method static int countSince(\Illuminate\Support\Carbon $since)
 * @method static list<array{exception: string, message: string, where: string, occurrences: int, last_seen_at: string|null}> recent(\Illuminate\Support\Carbon $since, int $limit = 5)
 * @method static int dropped()
 * @method static void assertRecorded(string|\Closure $exception, ?\Closure $callback = null)
 * @method static void assertNotRecorded(string|\Closure $exception, ?\Closure $callback = null)
 * @method static void assertNothingRecorded()
 *
 * @see \Ruvelo\Errors\Errors
 */
class Errors extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Ruvelo\Errors\Errors::class;
    }
}
