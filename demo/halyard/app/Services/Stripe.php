<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;

class Stripe
{
    /** @return array{id: string} */
    public function charge(string $customer, int $amount, string $plan): array
    {
        // What Laravel's HTTP client throws when Stripe doesn't answer in time.
        throw new ConnectionException(
            'cURL error 28: Operation timed out after 10002 milliseconds with 0 bytes received '
            .'(see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.stripe.com/v1/payment_intents'
        );
    }
}
