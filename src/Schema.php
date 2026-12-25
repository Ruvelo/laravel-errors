<?php

declare(strict_types=1);

namespace Ruvelo\Errors;

use Ruvelo\Errors\Models\Issue;
use Throwable;

/**
 * Whether the error tables have a column or table yet: what a release
 * adds is only read and written once its migration has run. Asked once
 * per process.
 *
 * @internal
 */
final class Schema
{
    /** @var array<string, bool> */
    private static array $known = [];

    public static function has(string $table, ?string $column = null): bool
    {
        $key = (string) config('errors.connection').'|'.$table.'.'.$column;

        if (isset(self::$known[$key])) {
            return self::$known[$key];
        }

        try {
            $schema = (new Issue)->getConnection()->getSchemaBuilder();

            return self::$known[$key] = $column === null ? $schema->hasTable($table) : $schema->hasColumn($table, $column);
        } catch (Throwable) {
            return false;
        }
    }

    /** After migrating, or in tests that change the tables. */
    public static function forget(): void
    {
        self::$known = [];
    }
}
