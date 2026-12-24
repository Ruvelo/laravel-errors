<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ruvelo\Errors\Capture\UserAgent;

final class UserAgentTest extends TestCase
{
    /** @return iterable<string, array{string, array{browser: string|null, os: string|null, device: string|null}}> */
    public static function agents(): iterable
    {
        yield 'Chrome on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', ['browser' => 'Chrome 131', 'os' => 'Windows', 'device' => 'desktop']];
        yield 'Edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.2903.70', ['browser' => 'Edge 131', 'os' => 'Windows', 'device' => 'desktop']];
        yield 'Safari on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', ['browser' => 'Safari 18', 'os' => 'iOS 18', 'device' => 'phone']];
        yield 'Samsung on Android' => ['Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36', ['browser' => 'Samsung Internet 26', 'os' => 'Android 14', 'device' => 'phone']];
        yield 'Firefox on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14.7; rv:133.0) Gecko/20100101 Firefox/133.0', ['browser' => 'Firefox 133', 'os' => 'macOS', 'device' => 'desktop']];
        yield 'iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1', ['browser' => 'Safari 17', 'os' => 'iOS 17', 'device' => 'tablet']];
        yield 'a crawler' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', ['browser' => 'Bot', 'os' => null, 'device' => 'bot']];
    }

    /** @param  array{browser: string|null, os: string|null, device: string|null}  $expected */
    #[DataProvider('agents')]
    public function test_rules_name_the_browser_system_and_device(string $agent, array $expected): void
    {
        $this->assertSame($expected, UserAgent::byRules($agent));
    }

    public function test_no_agent_is_nothing(): void
    {
        $this->assertSame(['browser' => null, 'os' => null, 'device' => null], UserAgent::describe(null));
        $this->assertSame(['browser' => null, 'os' => null, 'device' => null], UserAgent::describe('  '));
    }
}
