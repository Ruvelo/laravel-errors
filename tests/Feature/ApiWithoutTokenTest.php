<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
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

    public function test_the_apps_own_middleware_and_the_gate_guard_it(): void
    {
        config(['errors.api.middleware' => ['api', 'auth.basic']]);
        Gate::define('viewErrors', fn ($user = null): bool => $user?->getAuthIdentifier() === 7);

        // The route is registered at boot with the defaults; what matters is
        // that ApiToken lets an app-guarded feed through, for whom the gate allows.
        $this->getJson('/api/errors')->assertForbidden();

        $this->actingAs(new GenericUser(['id' => 7]));
        $this->getJson('/api/errors')->assertOk();
    }

    public function test_middleware_alone_is_not_enough(): void
    {
        config(['errors.api.middleware' => ['api', 'web']]);

        // Not local, and viewErrors not defined: nobody.
        $this->getJson('/api/errors')->assertForbidden();
    }
}
