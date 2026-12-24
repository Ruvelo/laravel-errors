<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use PDOException;

/** Halyard is made up: this code exists so the demo's errors have real traces. */
class InvoiceController
{
    public function download(int $invoice)
    {
        $pdf = $this->lockAndRender($invoice);

        return response($pdf, 200, ['Content-Type' => 'application/pdf']);
    }

    public function show(int $invoice)
    {
        $data = ['number' => 'HAL-'.$invoice, 'total' => 129_00, 'lines' => [['Growth plan', 129_00]]];

        return view('invoices.show', ['invoice' => $data]);
    }

    private function lockAndRender(int $invoice): string
    {
        // Two workers regenerating the same PDF at once.
        throw new QueryException(
            'mysql',
            'select * from `invoices` where `id` = ? limit 1 for update',
            [$invoice],
            new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'),
        );
    }
}
