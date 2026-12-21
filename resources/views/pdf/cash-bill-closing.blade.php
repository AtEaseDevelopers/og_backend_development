<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Daily Cash Bill Closing {{ $from->format('d/m/Y') }}</title>
    {{-- Daily Cash Bill Closing (user, 22 Dec 2026; the client's sample "Cash Bill Listing by Receipt Date"); black only --}}
    <style>
        @page { margin: 24px 26px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #000; }
        .head { width: 100%; margin-bottom: 8px; }
        .head td { vertical-align: top; }
        .company { font-size: 13px; font-weight: bold; }
        .title { font-size: 12px; font-weight: bold; margin-top: 6px; }
        .right { text-align: right; }
        .rows { width: 100%; border-collapse: collapse; }
        .rows th { text-align: left; border-top: 1px solid #000; border-bottom: 1px solid #000; padding: 4px 4px; }
        .rows td { padding: 3px 4px; vertical-align: top; }
        .rows th.right, .rows td.right { text-align: right; }
        .day td { border-top: 1px solid #000; font-weight: bold; }
        .totals { width: 42%; border-collapse: collapse; margin-top: 16px; }
        .totals td, .totals th { border: 1px solid #000; padding: 5px 8px; }
        .totals th { text-align: left; }
        .totals th.right { text-align: right; }
        .sign { width: 100%; margin-top: 34px; }
        .sign td { width: 33%; padding-right: 30px; }
        .sign .line { border-top: 1px solid #000; padding-top: 4px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $company_name }}</div>
                <div class="title">DAILY CASH BILL CLOSING REPORT</div>
                <div>Branch : {{ $branch }}</div>
            </td>
            <td class="right">
                <div>Printed : {{ now()->format('d/m/Y H:i') }}</div>
                <div style="margin-top: 18px;">Received date : {{ $from->format('d/m/Y') }} to {{ $until->format('d/m/Y') }}</div>
            </td>
        </tr>
    </table>

    <table class="rows">
        <thead>
            <tr>
                <th>CB No.</th>
                <th>CB Date</th>
                <th>CSN No.</th>
                <th>D/O No.</th>
                <th>Paid by</th>
                <th>Rec. Date &amp; Time</th>
                <th>Customer</th>
                <th>Name of Customer</th>
                <th class="right">Sub Total</th>
                <th class="right">SST</th>
                <th class="right">RD</th>
                <th class="right">Received</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($days as $day => $payments)
                @foreach ($payments as $payment)
                    @php
                        $bill = \App\Filament\Pages\ReportDetail::billOf($payment);
                        $csns = collect(\App\Filament\Pages\ReportDetail::csnLines($payment))->map(fn ($line) => explode(' / ', $line, 2));
                    @endphp
                    <tr>
                        <td>{{ $bill?->number ?? '—' }}</td>
                        <td>{{ $bill?->invoice_date?->format('d/m/Y') }}</td>
                        <td>{!! $csns->map(fn ($c) => e($c[0]))->implode('<br>') ?: '—' !!}</td>
                        <td>{!! $csns->map(fn ($c) => e($c[1] ?? '-'))->implode('<br>') !!}</td>
                        <td>{{ \App\Enums\PaymentMethod::tryFrom((string) $payment->method)?->getLabel() ?? $payment->method }}@if (filled($payment->reference))<br>{{ $payment->reference }}@endif</td>
                        <td>{{ $payment->created_at?->format('d/m/Y H:i') }}</td>
                        <td>{{ $payment->customer?->code }}</td>
                        <td>{{ $payment->customer?->company_name }}</td>
                        <td class="right">{{ number_format((float) $bill?->subtotal, 2) }}</td>
                        <td class="right">{{ number_format((float) $bill?->tax_amount, 2) }}</td>
                        <td class="right">{{ (float) $bill?->rounding_amount != 0.0 ? number_format((float) $bill->rounding_amount, 2) : '' }}</td>
                        <td class="right">{{ number_format((float) $payment->amount, 2) }}</td>
                    </tr>
                @endforeach
                <tr class="day">
                    <td colspan="11" class="right">Total received {{ $day }} ({{ $payments->count() }})</td>
                    <td class="right">{{ number_format((float) $payments->sum('amount'), 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="12">No Cash Bill payment received.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table class="totals">
        <tr><th>Summary</th><th class="right">Payments</th><th class="right">Amount (RM)</th></tr>
        @foreach ($summary['groups'] as $group)
            <tr><td>{{ $group['label'] }}</td><td class="right">{{ $group['count'] }}</td><td class="right">{{ number_format($group['amount'], 2) }}</td></tr>
        @endforeach
        <tr><th>Total</th><th class="right">{{ $summary['count'] }}</th><th class="right">{{ number_format($summary['total'], 2) }}</th></tr>
    </table>

    <table class="sign">
        <tr>
            <td><div style="height: 44px;"></div><div class="line">Prepared by</div></td>
            <td><div style="height: 44px;"></div><div class="line">Checked by</div></td>
            <td><div style="height: 44px;"></div><div class="line">Received by</div></td>
        </tr>
    </table>
</body>
</html>
