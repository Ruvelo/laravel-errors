<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\View\ViewException;
use RuntimeException;
use Ruvelo\Errors\Capture\Fingerprint;
use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\Contracts\Fingerprinted;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class GroupingTest extends TestCase
{
    private function fingerprint(\Throwable $e): string
    {
        return $this->app->make(Fingerprint::class)->for($e);
    }

    public function test_the_same_function_is_the_same_error_whatever_the_line_and_message(): void
    {
        $this->assertSame($this->fingerprint(Failures::charge(500)), $this->fingerprint(Failures::charge(5)));
    }

    public function test_another_function_is_another_error(): void
    {
        $this->assertNotSame($this->fingerprint(Failures::charge(5)), $this->fingerprint(Failures::refund()));
    }

    public function test_another_class_is_another_error(): void
    {
        $this->assertNotSame($this->fingerprint(new RuntimeException('x')), $this->fingerprint(new \LogicException('x')));
    }

    public function test_without_app_frames_the_message_decides_with_values_taken_out(): void
    {
        // An app whose code none of these frames is in.
        $elsewhere = new Fingerprint(new StackTrace('/nowhere'));

        $this->assertSame(
            $elsewhere->for(new RuntimeException("Scheduled command ['/usr/bin/php' 'artisan' news:fetch] failed with exit code [1].")),
            $elsewhere->for(new RuntimeException("Scheduled command ['/usr/bin/php8.4' 'artisan' news:fetch] failed with exit code [255].")),
        );
        $this->assertNotSame(
            $elsewhere->for(new RuntimeException("Scheduled command ['php' 'artisan' news:fetch] failed with exit code [1].")),
            $elsewhere->for(new RuntimeException("Scheduled command ['php' 'artisan' mail:digest] failed with exit code [1].")),
        );
        $this->assertSame($elsewhere->for(new RuntimeException('Timeout after 30 seconds for order 1234')), $elsewhere->for(new RuntimeException('Timeout after 5 seconds for order 99')));
    }

    public function test_message_normalising(): void
    {
        $this->assertSame(
            'User <n> not found: <value>, <uuid>, <hash>',
            Fingerprint::normalise("User 42 not found: 'ada@example.com', 2f1c7a9e-1b2d-4c3e-8f9a-0b1c2d3e4f5a, a94a8fe5ccb19ba61c4c0873d391e987"),
        );
    }

    public function test_an_exception_can_say_what_it_is(): void
    {
        $a = new class('one') extends RuntimeException implements Fingerprinted
        {
            public function fingerprint(): string
            {
                return 'payments';
            }
        };
        $b = new class('two') extends \LogicException implements Fingerprinted
        {
            public function fingerprint(): string
            {
                return 'payments';
            }
        };

        $this->assertSame($this->fingerprint($a), $this->fingerprint($b));
    }

    public function test_a_callback_can_group(): void
    {
        Errors::fingerprintUsing(fn (\Throwable $e): ?string => str_contains($e->getMessage(), 'Stripe') ? 'stripe' : null);

        try {
            $this->assertSame($this->fingerprint(new RuntimeException('Stripe is down')), $this->fingerprint(new \LogicException('Stripe again')));
            $this->assertNotSame($this->fingerprint(new RuntimeException('a')), $this->fingerprint(new \LogicException('a')));
        } finally {
            Errors::fingerprintUsing(null);
        }
    }

    public function test_a_view_error_is_the_error_inside_it_at_its_blade_file(): void
    {
        Route::get('/broken', fn () => view('broken', ['customer' => null]));

        $this->get('/broken')->assertStatus(500);

        $issue = $this->onlyIssue();

        $this->assertNotSame(ViewException::class, $issue->exception);
        $this->assertSame('tests/Fixtures/views/broken.blade.php', $issue->file);

        $occurrence = $issue->occurrenceRecords()->firstOrFail();
        $this->assertSame(ViewException::class, $occurrence->exception);
        $this->assertSame('tests/Fixtures/views/broken.blade.php', $occurrence->trace[0]['file']);
        $this->assertTrue($occurrence->trace[0]['app']);
    }

    public function test_frames_put_the_throw_site_first_with_code(): void
    {
        $frames = $this->app->make(StackTrace::class)->frames(Failures::thrown());

        $this->assertSame('tests/Fixtures/Failures.php', $frames[0]['file']);
        $this->assertSame('Ruvelo\Errors\Tests\Fixtures\Failures::deep', $frames[0]['function']);
        $this->assertTrue($frames[0]['app']);
        $this->assertArrayHasKey($frames[0]['line'], $frames[0]['code'] ?? []);
        $this->assertStringContainsString("throw new RuntimeException('Deep failure');", $frames[0]['code'][$frames[0]['line']]);
        $this->assertSame('Ruvelo\Errors\Tests\Fixtures\Failures::thrown', $frames[1]['function']);

        $vendor = array_values(array_filter($frames, fn (array $frame): bool => str_starts_with($frame['file'], 'vendor/')));
        $this->assertNotEmpty($vendor);
        $this->assertFalse($vendor[0]['app']);
        $this->assertArrayNotHasKey('code', $vendor[0]);
    }

    public function test_recorded_issues_group(): void
    {
        $this->reportNow(Failures::charge(500));
        $this->reportNow(Failures::charge(5));
        $this->reportNow(Failures::refund());

        $this->assertSame(2, Issue::query()->count());
        $this->assertSame([2, 1], Issue::query()->orderBy('id')->pluck('occurrences')->all());
        $this->assertSame('Card declined for 5, small amount', Issue::query()->orderBy('id')->firstOrFail()->message);
    }
}
