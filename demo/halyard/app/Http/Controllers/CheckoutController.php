<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Stripe;

class CheckoutController
{
    public function __construct(private Stripe $stripe) {}

    public function pay(string $plan)
    {
        $intent = $this->stripe->charge(customer: 'cus_Q2l9Vb', amount: 129_00, plan: $plan);

        return redirect('/billing')->with('paid', $intent['id']);
    }
}
