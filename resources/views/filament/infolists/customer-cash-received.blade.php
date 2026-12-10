{{-- cash received from this customer (user, 10 Dec 2026: a credit customer may also be billed on a Cash Bill): its
     Cash Bills with a payment, the newest first; they do not use the credit limit. Styles: customer-credit-usage --}}
@php
    $customer = $getRecord();
    // cash received from this customer (user, 10 Dec 2026: a credit customer may also be billed on a Cash Bill):
    // its Cash Bills with a payment, the newest first; they do not use the credit limit
    $cashBills = \App\Domains\Billing\Models\Invoice::query()
        ->where('customer_id', $customer->id)
        ->where('type', 'cash_bill')
        ->where('status', '!=', \App\Enums\InvoiceStatus::Cancelled->value)
        ->withSum(['payments as paid_sum' => fn ($q) => $q->where('status', 'completed')], 'amount')
        ->orderByDesc('invoice_date')->orderByDesc('id')
        ->get()
        ->filter(fn ($bill) => (float) $bill->paid_sum > 0);
    $cashTotal = round((float) $cashBills->sum('paid_sum'), 2);
@endphp
<div class="cv-credit">
    <div class="cv-credit-sum" style="grid-template-columns: repeat(2, minmax(0, 1fr))">
        <div class="cv-credit-box"><div class="cv-credit-k">Cash received</div><div class="cv-credit-v">RM {{ number_format($cashTotal, 2) }}</div></div>
        <div class="cv-credit-box"><div class="cv-credit-k">Cash Bills</div><div class="cv-credit-v">{{ $cashBills->count() }}</div></div>
    </div>
    <div class="cv-credit-scroll">
        <table class="cv-credit-table">
            <thead><tr><th>Document</th><th>Date</th><th class="num">Received (RM)</th></tr></thead>
            <tbody>
                @foreach ($cashBills as $bill)
                    <tr>
                        <td><strong>Cash Bill {{ $bill->number }}</strong><div class="cv-credit-note">Total RM {{ number_format((float) $bill->total_amount, 2) }}</div></td>
                        <td>{{ $bill->invoice_date?->format('d/m/Y') ?? '—' }}</td>
                        <td class="num">{{ number_format((float) $bill->paid_sum, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="cv-credit-note" style="margin-top:.4rem">Not counted in the credit used.</div>
</div>
