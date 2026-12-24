<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportException;

class SendDunningEmail implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public int $invoice) {}

    public function handle(): void
    {
        $number = DB::table('invoices')->where('id', $this->invoice)->value('number');
        Log::warning("Invoice {$number} is 14 days overdue");

        throw new TransportException('Connection could not be established with host "smtp.postmark.test:587": stream_socket_client(): Unable to connect (Connection refused)');
    }
}
