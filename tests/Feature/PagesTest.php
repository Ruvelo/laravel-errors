<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class PagesTest extends TestCase
{
    private function allow(): void
    {
        Gate::define('viewErrors', fn ($user = null): bool => true);
    }

    public function test_the_pages_are_local_only_by_default(): void
    {
        $this->get('/errors')->assertForbidden();

        $this->app['env'] = 'local';
        $this->get('/errors')->assertOk();
    }

    public function test_the_list(): void
    {
        $this->allow();
        $this->reportNow(Failures::refund());
        $this->reportNow(Failures::charge(1));

        $this->get('/errors')
            ->assertOk()
            ->assertSee('RuntimeException')
            ->assertSee('Card declined')
            ->assertSee('tests/Fixtures/Failures.php')
            ->assertSee('Open <span class="errors-muted">2</span>', false);
    }

    public function test_search_and_tabs(): void
    {
        $this->allow();
        $this->reportNow(Failures::refund());
        $this->reportNow(new \LogicException('Basket is empty'));
        Issue::query()->where('exception', \LogicException::class)->update(['status' => Issue::RESOLVED]);

        $this->get('/errors?q=card')->assertSee('Card declined')->assertDontSee('Basket is empty');
        $this->get('/errors?status=resolved')->assertSee('Basket is empty')->assertDontSee('Card declined');
        $this->get('/errors?q=nothing-like-it')->assertSee('No error matches');
    }

    public function test_an_error_page_shows_the_trace_with_code_and_the_request(): void
    {
        $this->allow();
        Route::get('/pay', fn () => throw Failures::refund());
        $this->get('/pay?coupon=XMAS');

        $issue = Issue::query()->firstOrFail();

        $this->get('/errors/'.$issue->id)
            ->assertOk()
            ->assertSee('Card declined')
            ->assertSee('Ruvelo\Errors\Tests\Fixtures\Failures::refund')
            ->assertSee("return new RuntimeException('Card declined');")
            ->assertSee('GET http://localhost/pay?coupon=XMAS')
            ->assertSee('frames in the framework and packages');
    }

    public function test_an_error_page_leads_with_what_went_wrong_and_where(): void
    {
        $this->allow();
        $this->reportNow(Failures::refund());
        $issue = Issue::query()->firstOrFail();

        $this->get('/errors/'.$issue->id)
            ->assertSee('<h1 class="errors-title">Card declined</h1>', false)
            ->assertSee('<span class="errors-type">RuntimeException</span> in <code>', false)
            ->assertSee('Failures::refund()</code>', false)
            ->assertDontSee('<div class="errors-message-box">', false);

        $issue->update(['status' => Issue::RESOLVED, 'resolved_at' => now()]);

        $this->get('/errors/'.$issue->id)
            ->assertSee('class="errors-status errors-resolved"', false)
            ->assertSee('it reopens as Back again');
    }

    public function test_resolving_ignoring_and_reopening(): void
    {
        $this->allow();
        $this->reportNow(Failures::refund());
        $issue = Issue::query()->firstOrFail();

        $this->post('/errors/'.$issue->id.'/status', ['status' => 'resolved'])->assertRedirect('/errors/'.$issue->id);
        $this->assertSame(Issue::RESOLVED, $issue->refresh()->status);

        $this->post('/errors/'.$issue->id.'/status', ['status' => 'ignored']);
        $this->assertSame(Issue::IGNORED, $issue->refresh()->status);

        $this->post('/errors/'.$issue->id.'/status', ['status' => 'open']);
        $this->assertSame(Issue::OPEN, $issue->refresh()->status);

        $this->post('/errors/'.$issue->id.'/status', ['status' => 'deleted'])->assertStatus(422);
    }

    public function test_the_page_warns_when_the_rate_limit_dropped_errors(): void
    {
        $this->allow();
        config(['errors.rate_limit' => 1]);

        $this->reportNow(new \RuntimeException('one'));
        $this->reportNow(new \RuntimeException('two'));

        $this->get('/errors')->assertSee('1 error was not written in the last hour');
    }

    public function test_search_takes_wildcards_as_typed(): void
    {
        $this->allow();
        $this->reportNow(new \RuntimeException('Discount over 50% refused'));
        $this->reportNow(new \LogicException('Discount over 500 refused'));
        $this->reportNow(new \DomainException('Slug user_name taken'));
        $this->reportNow(new \UnexpectedValueException('Slug username taken'));

        $this->get('/errors?q=50%25')->assertSee('over 50% refused')->assertDontSee('over 500 refused');
        $this->get('/errors?q=user_name')->assertSee('user_name taken')->assertDontSee('username taken');
        $this->get('/errors?q=DISCOUNT')->assertSee('over 50% refused')->assertSee('over 500 refused');
    }

    public function test_the_pages_are_never_framed_or_cached(): void
    {
        $this->allow();
        $this->reportNow(Failures::refund());

        foreach (['/errors', '/errors/'.Issue::query()->firstOrFail()->id] as $url) {
            $this->get($url)
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('no-store', (string) $this->get($url)->headers->get('Cache-Control'));
        }
    }

    public function test_an_unknown_error_is_a_404(): void
    {
        $this->allow();

        $this->get('/errors/999')->assertNotFound();
        $this->post('/errors/999/status', ['status' => 'resolved'])->assertNotFound();
    }

    public function test_inline_styles_and_scripts_carry_the_csp_nonce(): void
    {
        $this->allow();
        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();
        Vite::useCspNonce('n0nce');

        foreach (['/errors', "/errors/{$issue->id}"] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();

            $this->assertSame(substr_count($html, '<style'), preg_match_all('/<style\s+nonce="n0nce"/', $html), $url);
            $this->assertSame(substr_count($html, '<script'), preg_match_all('/<script\s+nonce="n0nce"/', $html), $url);
            $this->assertGreaterThan(0, substr_count($html, '<script'), $url);
            $this->assertStringNotContainsString(' style="', $html, $url);
            $this->assertStringNotContainsString(' onchange="', $html, $url);
        }
    }

    public function test_the_pages_follow_the_apps_translations(): void
    {
        $this->allow();
        $this->reportNow(Failures::refund());
        $issue = $this->onlyIssue();
        app('translator')->addLines(['dashboard.all_errors' => 'Toutes les erreurs', 'dashboard.statuses.open' => 'Ouvertes', 'dashboard.stack_trace' => 'Pile d’appels'], 'fr', 'ruvelo-errors');
        app()->setLocale('fr');

        $this->get('/errors')->assertSee('Toutes les erreurs · Errors', false)->assertSee('Ouvertes <span class="errors-muted">1</span>', false);
        $this->get("/errors/{$issue->id}")->assertSee('Pile d’appels')->assertSee('Occurrences');
    }
}
