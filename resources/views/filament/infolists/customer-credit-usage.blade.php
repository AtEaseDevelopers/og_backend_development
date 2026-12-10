{{-- the customer's credit limit now (user, 10 Dec 2026): limit, used, left, and the documents the used amount comes
     from - open invoices with their unpaid balance, then Credit / Term CSNs not invoiced yet --}}
@php
    $customer = $getRecord();
    $rows = \App\Domains\Quotation\Actions\EvaluateCreditEligibility::breakdown($customer);
    $limit = (float) $customer->credit_limit;
    $used = round(array_sum(array_column($rows, 'amount')), 2);
    $left = round($limit - $used, 2);
    $rm = fn (float $v) => 'RM '.number_format($v, 2);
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
    <style>
        .cv-credit-sum { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .5rem; margin-bottom: .6rem; }
        .cv-credit-box { border: 1px solid rgba(128,128,128,.25); border-radius: .5rem; padding: .4rem .6rem; }
        .cv-credit-k { font-size: .68rem; text-transform: uppercase; letter-spacing: .03em; opacity: .7; }
        .cv-credit-v { font-size: .95rem; font-weight: 700; }
        .cv-credit-over { color: #dc2626; }
        .cv-credit-ok { color: #16a34a; }
        .cv-credit-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
        .cv-credit-table th { text-align: left; font-size: .68rem; text-transform: uppercase; letter-spacing: .03em; opacity: .7; padding: .25rem .4rem; border-bottom: 1px solid rgba(128,128,128,.25); }
        .cv-credit-table td { padding: .3rem .4rem; border-bottom: 1px solid rgba(128,128,128,.12); vertical-align: top; }
        .cv-credit-table .num { text-align: right; white-space: nowrap; }
        .cv-credit-note { font-size: .72rem; opacity: .7; }
        .cv-credit-scroll { max-height: 16rem; overflow-y: auto; }
    </style>
    <div class="cv-credit-sum">
        <div class="cv-credit-box"><div class="cv-credit-k">Credit limit</div><div class="cv-credit-v">{{ $limit > 0 ? $rm($limit) : 'No limit set' }}</div></div>
        <div class="cv-credit-box"><div class="cv-credit-k">Used now</div><div class="cv-credit-v">{{ $rm($used) }}</div></div>
        <div class="cv-credit-box"><div class="cv-credit-k">{{ $limit > 0 && $left < 0 ? 'Over the limit' : 'Left' }}</div><div class="cv-credit-v {{ $limit > 0 ? ($left < 0 ? 'cv-credit-over' : 'cv-credit-ok') : '' }}">{{ $limit > 0 ? $rm(abs($left)) : '—' }}</div></div>
    </div>
    @if ($rows === [])
        <div class="cv-credit-note">Nothing owed now: no unpaid invoice and no Credit / Term CSN waiting for its invoice.</div>
    @else
        <div class="cv-credit-scroll">
            <table class="cv-credit-table">
                <thead><tr><th>Document</th><th>Date</th><th class="num">Used (RM)</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td><strong>{{ $row['type'] }} {{ $row['number'] }}</strong><div class="cv-credit-note">{{ $row['note'] }}</div></td>
                            <td>{{ $row['date'] ?? '—' }}</td>
                            <td class="num">{{ number_format($row['amount'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="cv-credit-note" style="margin-top:.4rem">Used = the unpaid balance of each open invoice (less its payments and credit notes) + each Credit / Term CSN not invoiced yet. A voided CSN is not counted.</div>
    @endif
    @if ($cashBills->isNotEmpty())
        <div class="cv-credit-k" style="margin-top:.7rem">Cash received (Cash Bills) · {{ $rm($cashTotal) }} · not counted in the credit used</div>
        <div class="cv-credit-scroll" style="max-height:11rem">
            <table class="cv-credit-table">
                <thead><tr><th>Document</th><th>Date</th><th class="num">Received (RM)</th></tr></thead>
                <tbody>
                    @foreach ($cashBills as $bill)
                        <tr>
                            <td><strong>Cash Bill {{ $bill->number }}</strong><div class="cv-credit-note">Total RM {{ number_format((float) $bill->total_amount, 2) }}{{ (float) $bill->paid_sum + 0.004 < (float) $bill->total_amount - $bill->creditedAmount() ? ' · balance counted above' : '' }}</div></td>
                            <td>{{ $bill->invoice_date?->format('d/m/Y') ?? '—' }}</td>
                            <td class="num">{{ number_format((float) $bill->paid_sum, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
