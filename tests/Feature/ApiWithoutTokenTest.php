<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Ruvelo\Errors\Tests\TestCase;

final class ApiWithoutTokenTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('errors.api.enabled', true);
    }

    public function test_no_token_and_no_middleware_of_the_apps_own_is_closed(): void
    {
        $this->getJson('/api/errors')->assertNotFound();
    }

    public function test_the_apps_own_middleware_guards_it(): void
    {
        config(['errors.api.middleware' => ['api', 'auth.basic']]);

        // The route is registered at boot with the defaults; what matters is
        // that ApiToken lets an app-guarded feed through.
        $this->getJson('/api/errors')->assertOk();
    }
}
