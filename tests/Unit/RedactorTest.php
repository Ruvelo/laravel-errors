<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ruvelo\Errors\Capture\Redactor;

final class RedactorTest extends TestCase
{
    private function redactor(): Redactor
    {
        $config = require __DIR__.'/../../config/errors.php';

        return new Redactor($config['redact']);
    }

    /** @return iterable<array{string, bool}> */
    public static function keys(): iterable
    {
        yield ['password', true];
        yield ['password_confirmation', true];
        yield ['api_key', true];
        yield ['apiKey', true];
        yield ['X-Session-Id', true];
        yield ['card_number', true];
        yield ['Authorization', true];
        yield ['access_token', true];
        yield ['pin', true];
        yield ['monkey', false];
        yield ['shipping', false];
        yield ['author', false];
        yield ['page', false];
        yield ['discard', false];
    }

    #[DataProvider('keys')]
    public function test_secret_keys(string $key, bool $secret): void
    {
        $this->assertSame($secret, $this->redactor()->isSecret($key), $key);
    }

    public function test_values_are_redacted_at_any_depth(): void
    {
        $this->assertSame([
            'user' => ['email' => 'a@b.c', 'password' => '[redacted]'],
            'api_key' => '[redacted]',
            'enum' => 'gold',
            'object' => 'stdClass',
        ], $this->redactor()->values([
            'user' => ['email' => 'a@b.c', 'password' => 'hunter2'],
            'api_key' => 'abc',
            'enum' => Tier::Gold,
            'object' => new \stdClass,
        ]));
    }

    public function test_query_strings(): void
    {
        $this->assertSame(
            'https://shop.test/pay?page=2&token=[redacted]&apiKey=[redacted]',
            $this->redactor()->url('https://shop.test/pay?page=2&token=abc&apiKey=xyz'),
        );
        $this->assertSame('https://shop.test/pay', $this->redactor()->url('https://shop.test/pay'));
    }

    public function test_messages(): void
    {
        $redactor = $this->redactor();

        $this->assertSame('Sent Bearer [redacted] to the API', $redactor->message('Sent Bearer eyJhbGciOiJIUzI1NiJ9.abc.def to the API'));
        $this->assertSame('Could not connect to mysql://shop:[redacted]@db/shop', $redactor->message('Could not connect to mysql://shop:s3cret@db/shop'));
        $this->assertSame('Failed with token=[redacted] and page=2', $redactor->message('Failed with token=abc123 and page=2'));
    }
}

enum Tier: string
{
    case Gold = 'gold';
}
