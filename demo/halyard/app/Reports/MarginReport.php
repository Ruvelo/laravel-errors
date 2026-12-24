<?php

declare(strict_types=1);

namespace App\Reports;

class MarginReport
{
    /** @param list<array{revenue: int, cost: int}> $plans */
    public function margins(array $plans): array
    {
        return array_map(fn (array $plan): float => ($plan['revenue'] - $plan['cost']) / $plan['revenue'], $plans);
    }
}
