<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\ErrorsServiceProvider;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Schema;
use Throwable;

abstract class TestCase extends Orchestra
{
    /** The package's root: tests/ is "the app's code", vendor/ is not. */
    protected const ROOT = __DIR__.'/..';

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::database());
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.name', 'Shop');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('view.paths', [__DIR__.'/Fixtures/views', ...(array) $app['config']->get('view.paths')]);

        $app->singleton(StackTrace::class, fn () => new StackTrace(realpath(self::ROOT) ?: self::ROOT));
    }

    /**
     * SQLite in memory, or the MySQL or PostgreSQL that DB_CONNECTION names
     * (CI runs the suite on all three).
     *
     * @return array<string, mixed>
     */
    private static function database(): array
    {
        $driver = getenv('DB_CONNECTION') ?: 'sqlite';

        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }

        return [
            'driver' => $driver,
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
            'database' => getenv('DB_DATABASE') ?: 'errors_test',
            'username' => getenv('DB_USERNAME') ?: 'root',
            'password' => getenv('DB_PASSWORD') ?: '',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'collation' => $driver === 'pgsql' ? null : 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ];
    }

    protected function setUp(): void
    {
        Schema::forget();

        parent::setUp();
    }

    /** After a test changes the error tables. */
    protected function schemaChanged(): void
    {
        Schema::forget();
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /** Reports as Laravel does, and writes at once. */
    protected function reportNow(Throwable $e): void
    {
        report($e);
        Errors::flush();
    }

    protected function onlyIssue(): Issue
    {
        $this->assertSame(1, Issue::query()->count(), 'Expected exactly one recorded error.');

        return Issue::query()->firstOrFail();
    }
}
