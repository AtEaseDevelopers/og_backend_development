{{-- the customer's extra money (user, 14 Dec 2026): money paid and not refunded, kept until it pays a new order on
     Create order. The balance, and the order each amount came from, the newest first. Styles: customer-credit-usage --}}
@php
    $customer = $getRecord();
    $credits = \App\Domains\Billing\Models\CustomerCredit::query()->withoutGlobalScopes()
        ->where('customer_id', $customer->id)
        ->where('amount', '>', 0)
        ->with('quotation:id,number')
        ->orderByDesc('id')
        ->get();
    $balance = \App\Domains\Billing\Models\CustomerCredit::availableFor($customer->id);
    $used = round((float) $credits->sum('used_amount'), 2);
@endphp
<div class="cv-credit">
    <div class="cv-credit-sum" style="grid-template-columns: repeat(2, minmax(0, 1fr))">
        <div class="cv-credit-box"><div class="cv-credit-k">Extra money</div><div class="cv-credit-v">RM {{ number_format($balance, 2) }}</div></div>
        <div class="cv-credit-box"><div class="cv-credit-k">Used</div><div class="cv-credit-v">RM {{ number_format($used, 2) }}</div></div>
    </div>
    <div class="cv-credit-scroll">
        <table class="cv-credit-table">
            <thead><tr><th>From order</th><th>Date</th><th class="num">Balance (RM)</th></tr></thead>
            <tbody>
                @foreach ($credits as $credit)
                    <tr>
                        <td>
                            @if ($credit->quotation)
                                <a href="{{ \App\Filament\Pages\OrderDetail::urlFor('order', $credit->quotation->id) }}"><strong>{{ $credit->quotation->number }}</strong></a>
                            @else
                                <strong>—</strong>
                            @endif
                            <div class="cv-credit-note">RM {{ number_format((float) $credit->amount, 2) }}@if ((float) $credit->used_amount > 0), used RM {{ number_format((float) $credit->used_amount, 2) }}@endif</div>
                        </td>
                        <td>{{ $credit->created_at?->format('d/m/Y') ?? '—' }}</td>
                        <td class="num">{{ number_format($credit->status === \App\Domains\Billing\Models\CustomerCredit::OPEN ? $credit->balance() : 0, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
