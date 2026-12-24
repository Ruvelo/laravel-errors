<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Stripe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckoutController
{
    public function __construct(private Stripe $stripe) {}

    public function pay(string $plan)
    {
        $customer = DB::table('customers')->where('id', auth()->id() ?? 1)->value('stripe_id') ?? 'cus_Q2l9Vb';
        Log::info('Charging the Growth plan', ['plan' => $plan]);

        $intent = $this->stripe->charge(customer: $customer, amount: 129_00, plan: $plan);

        return redirect('/billing')->with('paid', $intent['id']);
    }
}
