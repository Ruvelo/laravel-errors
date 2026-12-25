<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Feedback;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\FeedbackNotification;
use Ruvelo\Errors\Tests\TestCase;

final class FeedbackTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('errors.feedback.enabled', true);
        $app['config']->set('app.debug', false);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/checkout', fn () => throw new RuntimeException('Payment provider timed out'))->middleware('web');
    }

    /** The 500 page's token, once its error is written. */
    private function failAndGetToken(): string
    {
        $html = (string) $this->get('/checkout')->assertStatus(500)->getContent();
        $this->app->terminate();

        $this->assertSame(1, preg_match('/name="token" value="([^"]+)"/', $html, $match));

        return html_entity_decode($match[1]);
    }

    public function test_the_500_page_gets_the_form_and_the_answer_is_kept_with_the_error(): void
    {
        config(['errors.notifications.mail' => ['ops@shop.test']]);
        Notification::fake();

        $token = $this->failAndGetToken();

        $this->post('/errors/feedback', ['token' => $token, 'comments' => 'I clicked Pay twice', 'name' => 'Ana', 'email' => 'ana@example.com'])
            ->assertOk()->assertSee('Thank you');

        $feedback = Feedback::query()->sole();
        $this->assertSame(Issue::query()->sole()->id, $feedback->issue_id);
        $this->assertSame(['Ana', 'ana@example.com', 'I clicked Pay twice', '/checkout'], [$feedback->name, $feedback->email, $feedback->comments, $feedback->url]);
        Notification::assertSentOnDemand(FeedbackNotification::class, fn (FeedbackNotification $n): bool => $n->title() === 'Feedback in Shop: RuntimeException');

        Gate::define('viewErrors', fn ($user = null): bool => true);
        $this->get('/errors/'.$feedback->issue_id)->assertSee('I clicked Pay twice')->assertSee('mailto:ana@example.com', false);
    }

    public function test_a_token_is_good_once_for_a_day_and_cannot_be_made_up(): void
    {
        $token = $this->failAndGetToken();

        $this->post('/errors/feedback', ['token' => $token, 'comments' => 'First']);
        $this->post('/errors/feedback', ['token' => $token, 'comments' => 'Again'])->assertSee('Not sent');
        $this->post('/errors/feedback', ['token' => 'made-up', 'comments' => 'Hi'])->assertSee('Not sent');
        $this->post('/errors/feedback', ['token' => $this->failAndGetToken(), 'comments' => '   '])->assertSee('Not sent');

        $late = $this->failAndGetToken();
        Carbon::setTestNow(Carbon::now()->addHours(25));
        $this->post('/errors/feedback', ['token' => $late, 'comments' => 'Late'])->assertSee('Not sent');

        $this->assertSame(['First'], Feedback::query()->pluck('comments')->all());
    }

    public function test_notifications_go_once_an_hour_per_error(): void
    {
        config(['errors.notifications.mail' => ['ops@shop.test']]);
        Notification::fake();

        $this->post('/errors/feedback', ['token' => $this->failAndGetToken(), 'comments' => 'One']);
        $this->post('/errors/feedback', ['token' => $this->failAndGetToken(), 'comments' => 'Two']);

        $this->assertSame(2, Feedback::query()->count());
        Notification::assertSentOnDemandTimes(FeedbackNotification::class, 1);
    }

    public function test_not_in_debug_and_not_twice_on_a_page_that_has_it(): void
    {
        config(['app.debug' => true]);
        $this->assertStringNotContainsString('<form class="errors-feedback"', (string) $this->get('/checkout')->getContent());

        config(['app.debug' => false]);
        Route::get('/own', function () {
            report(new RuntimeException('Own page'));

            return response(Blade::render('<body>@errorsFeedback</body>'), 500);
        });

        $html = (string) $this->get('/own')->getContent();
        $this->assertSame(1, substr_count($html, '<form class="errors-feedback"'));
    }

    public function test_the_token_is_for_this_request_only(): void
    {
        $this->assertNull(Errors::lastEventToken());

        $this->get('/checkout');
        $this->app->terminate();

        $this->assertNull(Errors::lastEventToken());
    }
}
