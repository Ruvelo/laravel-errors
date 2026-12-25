<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Ruvelo\Errors\Tests\TestCase;

final class WeeklySummaryTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('errors.summary.weekly', true);
    }

    public function test_it_is_scheduled_on_monday_mornings_when_asked(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())->first(fn ($event) => $event->description === 'errors:summary');

        $this->assertNotNull($event);
        $this->assertSame('0 8 * * 1', $event->expression);
    }
}
