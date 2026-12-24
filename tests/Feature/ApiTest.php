<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class ApiTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('errors.api.enabled', true);
        $app['config']->set('errors.api.token', 'secret-token');
    }

    public function test_the_feed_needs_the_token(): void
    {
        $this->getJson('/api/errors')->assertUnauthorized();
        $this->getJson('/api/errors', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
    }

    public function test_the_feed(): void
    {
        $this->reportNow(Failures::refund());

        $this->getJson('/api/errors', ['Authorization' => 'Bearer secret-token'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('dropped', 0)
            ->assertJsonPath('errors.0.exception', 'RuntimeException')
            ->assertJsonPath('errors.0.message', 'Card declined')
            ->assertJsonPath('errors.0.status', 'open')
            ->assertJsonPath('errors.0.occurrences', 1)
            ->assertJsonStructure(['generated_at', 'errors' => [['fingerprint', 'where', 'first_seen', 'last_seen', 'regressed', 'url']]]);
    }

    public function test_a_dashboard_can_resolve_and_reopen(): void
    {
        $this->reportNow(Failures::refund());
        $issue = Issue::query()->firstOrFail();

        $this->postJson('/api/errors/'.$issue->fingerprint.'/resolve', [], ['Authorization' => 'Bearer secret-token'])
            ->assertOk()
            ->assertJson(['fingerprint' => $issue->fingerprint, 'status' => 'resolved']);
        $this->assertSame(Issue::RESOLVED, $issue->refresh()->status);

        $this->postJson('/api/errors/'.$issue->fingerprint.'/reopen', [], ['Authorization' => 'Bearer secret-token'])->assertJson(['status' => 'open']);
        $this->postJson('/api/errors/'.str_repeat('0', 64).'/resolve', [], ['Authorization' => 'Bearer secret-token'])->assertNotFound();
        $this->postJson('/api/errors/'.$issue->fingerprint.'/resolve')->assertUnauthorized();
    }
}
