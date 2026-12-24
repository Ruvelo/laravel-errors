<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\ErrorsServiceProvider;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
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
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.name', 'Shop');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('view.paths', [__DIR__.'/Fixtures/views', ...(array) $app['config']->get('view.paths')]);

        $app->singleton(StackTrace::class, fn () => new StackTrace(realpath(self::ROOT) ?: self::ROOT));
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
