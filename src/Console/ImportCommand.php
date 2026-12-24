<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ruvelo\Errors\Models\Issue;

/**
 * Brings in a hand-rolled error_events table: one row per error with a
 * fingerprint, exception, message, file, line, occurrences, created_at and
 * last_seen_at. Each becomes an issue with the same fingerprint, so
 * anything keyed to it (a dashboard's resolved list) still matches.
 */
final class ImportCommand extends Command
{
    use ReadsInput;

    /** @var string */
    protected $signature = 'errors:import {--table=error_events : The table to read} {--connection= : Its connection, if not the default} {--status=open : open, or resolved to start from a clean slate}';

    /** @var string */
    protected $description = 'Import errors from an error_events table (fingerprint, exception, message, file, line, occurrences)';

    public function handle(): int
    {
        $table = $this->stringOption('table');
        $connection = $this->option('connection');
        $connection = is_string($connection) && $connection !== '' ? $connection : null;

        if (! Schema::connection($connection)->hasTable($table)) {
            $this->components->error("There is no [{$table}] table.");

            return self::FAILURE;
        }

        $status = $this->stringOption('status');

        if (! in_array($status, Issue::STATUSES, true)) {
            $this->components->error('--status is open, resolved or ignored.');

            return self::FAILURE;
        }

        $imported = 0;
        $skipped = 0;
        $root = rtrim(str_replace('\\', '/', base_path()), '/').'/';

        DB::connection($connection)->table($table)->orderBy('id')->chunk(500, function ($rows) use (&$imported, &$skipped, $root, $status): void {
            foreach ($rows as $row) {
                $fingerprint = (string) ($row->fingerprint ?? '');

                if ($fingerprint === '' || Issue::query()->where('fingerprint', $fingerprint)->exists()) {
                    $skipped++;

                    continue;
                }

                $file = isset($row->file) ? str_replace('\\', '/', (string) $row->file) : null;
                $lastSeen = $row->last_seen_at ?? $row->updated_at ?? $row->created_at ?? null;

                Issue::query()->create([
                    'fingerprint' => mb_substr($fingerprint, 0, 64),
                    'exception' => (string) ($row->exception ?? 'Exception'),
                    'message' => (string) ($row->message ?? ''),
                    'file' => $file !== null && str_starts_with($file, $root) ? substr($file, strlen($root)) : $file,
                    'line' => isset($row->line) ? (int) $row->line : null,
                    'status' => $status,
                    'resolved_at' => $status === Issue::RESOLVED ? Carbon::now() : null,
                    'occurrences' => (int) ($row->occurrences ?? 1),
                    'first_seen_at' => isset($row->created_at) ? Carbon::parse($row->created_at) : null,
                    'last_seen_at' => $lastSeen !== null ? Carbon::parse($lastSeen) : null,
                ]);

                $imported++;
            }
        });

        $this->components->info(sprintf('Imported %d %s%s.', $imported, $imported === 1 ? 'error' : 'errors', $skipped > 0 ? ", skipped {$skipped} already there" : ''));

        return self::SUCCESS;
    }
}
