<?php

declare(strict_types=1);

namespace App\Console;

use RuntimeException;

class ReconcilePayouts
{
    public function __invoke(): void
    {
        $unmatched = 3;

        if ($unmatched > 0) {
            throw new RuntimeException("The bank feed has {$unmatched} payouts that match no invoice");
        }

    }
}
