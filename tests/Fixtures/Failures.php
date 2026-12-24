<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Fixtures;

use RuntimeException;

/** Exceptions thrown from known places in "the app's code". */
final class Failures
{
    public static function charge(int $amount): RuntimeException
    {
        if ($amount > 100) {
            return new RuntimeException("Card declined for {$amount}");
        }

        return new RuntimeException("Card declined for {$amount}, small amount");
    }

    public static function refund(): RuntimeException
    {
        return new RuntimeException('Card declined');
    }

    public static function thrown(): RuntimeException
    {
        try {
            self::deep();
        } catch (RuntimeException $e) {
            return $e;
        }

        throw new \LogicException('unreachable');
    }

    private static function deep(): void
    {
        throw new RuntimeException('Deep failure');
    }
}
