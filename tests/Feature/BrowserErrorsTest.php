<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Tests\TestCase;

final class BrowserErrorsTest extends TestCase
{
    private const CHROME = "TypeError: Cannot read properties of undefined (reading 'total')\n"
        ."    at updateCart (https://localhost/build/assets/app-BxK3d9aF.js:12:345)\n"
        ."    at HTMLButtonElement.<anonymous> (https://localhost/build/assets/app-BxK3d9aF.js:40:2)\n"
        .'    at https://cdn.example.com/vendor.js?v=3:1:99';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('errors.browser.enabled', true);
        $app['config']->set('app.url', 'https://localhost');
    }

    /**
     * @param  array<string, mixed>  $error
     * @param  array<string, string>  $headers
     */
    private function send(array $error = [], array $headers = []): TestResponse
    {
        $body = json_encode($error + ['n' => 'TypeError', 'm' => "Cannot read properties of undefined (reading 'total')", 's' => self::CHROME, 'u' => 'https://localhost/cart?step=2&token=abc', 'f' => '', 'l' => 0]);

        $response = $this->call('POST', 'https://localhost/errors/browser', [], [], [], $this->transformHeadersToServerVars($headers + [
            'Origin' => 'https://localhost',
            'Content-Type' => 'application/json',
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        ]), (string) $body);

        $this->app->terminate();

        return $response;
    }

    public function test_a_page_error_is_kept_with_its_frames_page_and_browser(): void
    {
        $this->send()->assertNoContent();

        $issue = Issue::query()->sole();
        $this->assertSame('Browser\\TypeError', $issue->exception);
        $this->assertSame('TypeError', $issue->shortException());
        $this->assertTrue($issue->isBrowser());
        $this->assertSame('/build/assets/app-BxK3d9aF.js', $issue->file);
        $this->assertSame(12, $issue->line);

        $occurrence = Occurrence::query()->sole();
        $this->assertEquals(['file' => '/build/assets/app-BxK3d9aF.js', 'line' => 12, 'function' => 'updateCart', 'app' => true], $occurrence->trace[0]);
        $this->assertSame('{anonymous}', $occurrence->trace[2]['function']);
        $this->assertSame('https://cdn.example.com/vendor.js', $occurrence->trace[2]['file']);
        $this->assertFalse($occurrence->trace[2]['app']);
        $this->assertSame('https://localhost/cart?step=2&token=[redacted]', $occurrence->request['url'] ?? null);
        $this->assertSame('browser GET /cart', $occurrence->source);
    }

    public function test_the_same_error_after_a_new_build_is_the_same_error(): void
    {
        $this->send();
        $this->send(['s' => str_replace('BxK3d9aF', 'Qm81LpZe', self::CHROME)]);
        $this->send(['m' => 'x is not a function', 'n' => 'TypeError']);

        $this->assertSame(2, Issue::query()->count());
        $this->assertSame(2, Issue::query()->where('message', 'like', 'Cannot read%')->value('occurrences'));
    }

    public function test_firefox_stacks_are_read_too(): void
    {
        $this->send(['s' => "updateCart@https://localhost/js/cart.js:7:11\n@https://localhost/js/cart.js:30:5\n"]);

        $trace = Occurrence::query()->sole()->trace;
        $this->assertEquals(['file' => '/js/cart.js', 'line' => 7, 'function' => 'updateCart', 'app' => true], $trace[0]);
        $this->assertCount(2, $trace);
    }

    public function test_other_sites_bots_noise_and_big_bodies_are_turned_away(): void
    {
        $this->send([], ['Origin' => 'https://evil.test']);
        $this->send([], ['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']);
        $this->send(['m' => 'Script error.', 's' => '']);
        $this->send(['m' => 'ResizeObserver loop completed with undelivered notifications.']);
        $this->send(['s' => "Error\n    at chrome-extension://abc/content.js:1:1"]);
        $this->send(['s' => str_repeat('x', 17000)]);

        config(['errors.browser.ignore' => ['undefined (reading']]);
        $this->send();

        $this->assertSame(0, Issue::query()->count());
    }

    public function test_one_address_is_heard_a_few_times_a_minute(): void
    {
        config(['errors.browser.per_minute' => 3]);

        for ($i = 0; $i < 6; $i++) {
            $this->send(['m' => 'Error number '.$i.' of '.$i.' things'])->assertNoContent();
        }

        $this->assertSame(3, (int) Issue::query()->sum('occurrences'));
    }

    public function test_the_directive_writes_the_script_with_the_csp_nonce(): void
    {
        Vite::useCspNonce('n0nce');

        $html = Blade::render('<head>@errorsBrowser</head>');

        $this->assertStringContainsString('<script nonce="n0nce">', $html);
        $this->assertStringContainsString('"u":"\/errors\/browser"', str_replace('/', '\/', $html));
        $this->assertLessThan(1400, strlen($html));

        config(['errors.browser.enabled' => false]);
        $this->assertSame('<head></head>', Blade::render('<head>@errorsBrowser</head>'));
    }

    public function test_the_list_and_the_page_say_it_is_from_the_browser(): void
    {
        Gate::define('viewErrors', fn ($user = null): bool => true);
        $this->send();
        $issue = Issue::query()->sole();

        $this->get('/errors')->assertSee('<span class="errors-badge errors-browser">Browser</span>', false);
        $this->get('/errors/'.$issue->id)->assertOk()->assertSee('updateCart')->assertDontSee('vscode://');
    }

    public function test_the_endpoint_takes_no_csrf_token(): void
    {
        $route = Route::getRoutes()->getByName('errors.browser');
        $this->assertNotNull($route);
        $this->assertContains('web', $route->middleware());

        $csrf = array_filter(['Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery', VerifyCsrfToken::class], class_exists(...));
        $this->app->make(Kernel::class); // gives the router the web group
        $run = $this->app->make('router')->gatherRouteMiddleware($route);
        $this->assertNotSame([], array_filter($run, fn ($m): bool => is_string($m) && str_contains($m, 'StartSession')));

        foreach ($run as $middleware) {
            foreach ($csrf as $class) {
                $this->assertFalse(is_string($middleware) && is_a(explode(':', $middleware)[0], $class, true), $middleware.' still runs');
            }
        }
    }
}
