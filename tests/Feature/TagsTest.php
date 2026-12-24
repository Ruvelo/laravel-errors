<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LogicException;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class TagsTest extends TestCase
{
    private const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/checkout/{step}', fn () => throw Failures::refund());
        Gate::define('viewErrors', fn ($user = null): bool => true);
    }

    private function visit(int $user, string $agent): void
    {
        $this->actingAs(new GenericUser(['id' => $user]))
            ->get('/checkout/pay', ['User-Agent' => $agent])
            ->assertStatus(500);
    }

    public function test_each_occurrence_is_tagged_and_counted_per_error(): void
    {
        config(['errors.release' => 'v2.1.0']);

        $this->visit(1, self::FIREFOX);
        $this->visit(1, self::FIREFOX);
        $this->visit(2, self::IPHONE);

        $issue = $this->onlyIssue();
        $this->assertSame(2, $issue->users);

        $occurrence = $issue->occurrenceRecords()->latest('id')->firstOrFail();
        // MySQL's JSON columns keep keys in their own order.
        $this->assertEquals([
            'release' => 'v2.1.0',
            'environment' => 'testing',
            'url' => 'GET /checkout/{step}',
            'user' => '2',
            'browser' => 'Safari 18',
            'os' => 'iOS 18',
            'device' => 'phone',
        ], $occurrence->tags);

        $breakdown = $issue->breakdown();
        $this->assertSame(['release', 'environment', 'url', 'browser', 'os', 'device'], array_keys($breakdown));
        $this->assertSame([
            ['value' => 'Firefox 133', 'count' => 2, 'share' => 66.7],
            ['value' => 'Safari 18', 'count' => 1, 'share' => 33.3],
        ], $breakdown['browser']);
        $this->assertArrayNotHasKey('user', $breakdown);

        $this->get('/errors/'.$issue->id)
            ->assertOk()
            ->assertSee('Breakdown')
            ->assertSee('Firefox 133')
            ->assertSee('66.7%')
            ->assertSee('People');
    }

    public function test_context_keys_named_in_config_become_tags_but_never_secrets(): void
    {
        config(['errors.tags' => ['tenant', 'api_token']]);
        Context::add('tenant', 'acme');
        Context::add('api_token', 'abc');

        $this->reportNow(Failures::refund());

        $tags = $this->onlyIssue()->occurrenceRecords()->firstOrFail()->tags;
        $this->assertSame('acme', $tags['tenant'] ?? null);
        $this->assertArrayNotHasKey('api_token', $tags ?? []);
    }

    public function test_a_tag_keeps_a_bounded_number_of_values(): void
    {
        config(['errors.tags' => ['tenant']]);

        foreach (range(1, 103) as $i) {
            Context::add('tenant', "t{$i}");
            $this->reportNow(Failures::refund());
        }

        $this->assertSame(100, DB::table('error_tags')->where('key', 'tenant')->count());
        $this->assertSame(103, $this->onlyIssue()->occurrences);
    }

    public function test_the_list_filters_by_period_environment_release_and_tag(): void
    {
        // Outside a request first: after one, tests keep its request around.
        config(['errors.release' => 'v2']);
        $this->reportNow(new LogicException('Basket is empty'));

        config(['errors.release' => 'v1']);
        $this->visit(1, self::FIREFOX);

        Issue::query()->where('exception', LogicException::class)->update(['last_seen_at' => now()->subDays(3)]);

        $this->get('/errors?release=v1')->assertSee('Card declined')->assertDontSee('Basket is empty');
        $this->get('/errors?release=v2')->assertSee('Basket is empty')->assertDontSee('Card declined');
        $this->get('/errors?tag=browser:Firefox+133')->assertSee('Card declined')->assertDontSee('Basket is empty')->assertSee('browser: Firefox 133 ×');
        $this->get('/errors?period=24h')->assertSee('Card declined')->assertDontSee('Basket is empty');
        $this->get('/errors?period=7d')->assertSee('Card declined')->assertSee('Basket is empty');
        $this->get('/errors?tag=browser:Lynx')->assertSee('No error matches these filters.');
        $this->get('/errors?period=nonsense&tag=nonsense')->assertOk()->assertSee('Card declined');
    }

    public function test_the_list_sorts_by_people_hit(): void
    {
        $this->visit(1, self::FIREFOX);
        $this->visit(2, self::FIREFOX);
        $this->actingAs(new GenericUser(['id' => 1]));
        foreach (range(1, 3) as $i) {
            $this->reportNow(new LogicException('Basket is empty'));
        }

        $this->get('/errors?sort=users')
            ->assertOk()
            ->assertSeeInOrder(['Card declined', '2 people', 'Basket is empty', '1 person']);
        $this->get('/errors?sort=count')->assertSeeInOrder(['Basket is empty', 'Card declined']);
    }
}
