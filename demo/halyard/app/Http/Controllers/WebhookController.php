<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use RuntimeException;

class WebhookController
{
    private const HANDLED = ['invoice.paid', 'invoice.payment_failed', 'customer.subscription.deleted'];

    public function stripe(string $event)
    {
        if (! in_array($event, self::HANDLED, true)) {
            throw new RuntimeException("Unhandled Stripe webhook event \"{$event}\"");
        }

        return response()->noContent();
    }
}
