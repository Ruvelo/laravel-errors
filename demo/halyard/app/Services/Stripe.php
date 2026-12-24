<?php

declare(strict_types=1);

namespace App\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class Stripe
{
    /** @return array{id: string} */
    public function charge(string $customer, int $amount, string $plan): array
    {
        Http::withToken('sk_live_demo')->get('https://api.stripe.com/v1/customers/'.$customer);

        // What Laravel's HTTP client throws when Stripe doesn't answer in
        // time: Guzzle's exception, wrapped.
        $message = 'cURL error 28: Operation timed out after 10002 milliseconds with 0 bytes received '
            .'(see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.stripe.com/v1/payment_intents';

        $guzzle = new ConnectException($message, new Request('POST', 'https://api.stripe.com/v1/payment_intents'));

        throw new ConnectionException($message, 0, $guzzle);
    }
}
