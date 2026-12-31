<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class YourLayoutTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['view']->addLocation(__DIR__.'/../Fixtures/views');
        Gate::define('viewErrors', fn ($user = null): bool => true);
    }

    public function test_without_a_layout_the_pages_stand_on_their_own(): void
    {
        $this->reportNow(Failures::refund());

        $this->get('/errors')->assertOk()
            ->assertSee('<body class="ruvelo-errors">', false)
            ->assertSee(':root {', false)
            ->assertSee('RuntimeException')
            ->assertDontSee('ruvelo-errors--embedded');
    }

    public function test_inside_your_layout_between_your_header_and_footer(): void
    {
        config(['errors.layout.view' => 'site']);
        $this->reportNow(Failures::refund());

        $html = $this->get('/errors')->assertOk()
            ->assertSeeInOrder(["The site's header", 'ruvelo-errors--embedded', 'RuntimeException', "The site's footer"], false)
            ->assertSee('var(--ruvelo-accent', false)
            ->getContent();

        // It leaves your page alone: no colours on :root, no colour scheme, no OS dark mode.
        $this->assertStringNotContainsString(':root {', $html);
        $this->assertStringNotContainsString('prefers-color-scheme', $html);
    }

    public function test_styles_go_in_your_head_section_when_you_name_one(): void
    {
        config(['errors.layout.view' => 'site', 'errors.layout.head_section' => 'head']);

        $this->get('/errors')->assertOk()
            ->assertSeeInOrder(['<head>', '<style', '</head>', "The site's header", 'ruvelo-errors--embedded'], false);
    }

    public function test_the_shared_ruvelo_settings_work_and_errors_ones_win(): void
    {
        $this->assertSame('content', config('errors.layout.section'));

        putenv('RUVELO_LAYOUT=site');
        putenv('ERRORS_SECTION=main');
        try {
            $config = require __DIR__.'/../../config/errors.php';
        } finally {
            putenv('RUVELO_LAYOUT');
            putenv('ERRORS_SECTION');
        }

        $this->assertSame(['view' => 'site', 'section' => 'main', 'head_section' => null], $config['layout']);
    }

    public function test_a_broken_layout_still_lets_you_see_the_errors(): void
    {
        config(['errors.layout.view' => 'broken']);

        $this->get('/errors')->assertOk()->assertSee('<body class="ruvelo-errors">', false);
        $this->app->terminate();

        // And the layout's own error is in the list.
        $this->get('/errors')->assertOk()->assertSee('Undefined variable $notDefinedAnywhere');
    }

    public function test_the_style_tag_carries_the_csp_nonce_inside_your_layout(): void
    {
        config(['errors.layout.view' => 'site']);
        Vite::useCspNonce('n0nce');

        $this->assertStringContainsString('nonce="n0nce"', (string) $this->get('/errors')->assertOk()->getContent());
    }

    public function test_every_class_on_the_pages_carries_the_prefix(): void
    {
        $this->reportNow(Failures::refund());
        $id = Issue::query()->value('id');
        config(['errors.layout.view' => 'site']);

        // Inside your layout, a class without the prefix would take your site's styles, or lose the package's own.
        foreach (['/errors', '/errors/'.$id] as $page) {
            $html = (string) $this->get($page)->assertOk()->getContent();
            $html = substr($html, (int) strpos($html, 'ruvelo-errors--embedded'));
            $html = substr($html, 0, (int) strpos($html, '<footer class="site-footer">'));
            preg_match_all('/class="([^"]*)"/', $html, $matches);

            foreach (preg_split('/\s+/', implode(' ', $matches[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                $this->assertMatchesRegularExpression('/^(errors-|ruvelo-errors)/', $class, "On {$page}");
            }
        }
    }
}
