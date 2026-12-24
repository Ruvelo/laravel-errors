<h1>Invoice {{ $invoice['number'] }}</h1>
<table>
    @foreach ($invoice['lines'] as [$label, $amount])
        <tr><td>{{ $label }}</td><td>{{ $amount / 100 }}</td></tr>
    @endforeach
    <tr><td>VAT ({{ $invoice['vat_rate'] }}%)</td><td>{{ $invoice['total'] * $invoice['vat_rate'] / 10000 }}</td></tr>
</table>
