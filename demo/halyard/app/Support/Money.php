<?php

declare(strict_types=1);

namespace App\Support;

class Money
{
    public static function format(int $cents, string $currency = 'GBP'): string
    {
        return number_format($cents / 100, 2).' '.$currency;
    }
}
