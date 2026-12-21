<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Daily COD Closing {{ $from->format('d/m/Y') }}</title>
    {{-- Daily COD Closing (client's sample "Advance Taken Receipt Listing by Date", 22 Dec 2026); black only --}}
    <style>
        @page { margin: 26px 30px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #000; }
        .head { width: 100%; margin-bottom: 10px; }
        .head td { vertical-align: top; }
        .company { font-size: 13px; font-weight: bold; }
        .title { font-size: 12px; font-weight: bold; margin-top: 6px; }
        .right { text-align: right; }
        .rows { width: 100%; border-collapse: collapse; }
        .rows th { text-align: left; border-top: 1px solid #000; border-bottom: 1px solid #000; padding: 4px 5px; }
        .rows td { padding: 3px 5px; vertical-align: top; }
        .rows th.right, .rows td.right { text-align: right; }
        .sum td { border-top: 1px solid #000; font-weight: bold; padding-bottom: 12px; }
        .grand td { border-top: 2px solid #000; border-bottom: 2px solid #000; font-weight: bold; }
        .totals { width: 55%; border-collapse: collapse; margin-top: 18px; }
        .totals td, .totals th { border: 1px solid #000; padding: 5px 8px; }
        .totals th { text-align: left; }
        .totals th.right { text-align: right; }
        .sign { width: 100%; margin-top: 40px; }
        .sign td { width: 33%; padding-right: 30px; }
        .sign .line { border-top: 1px solid #000; padding-top: 4px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $company_name }}</div>
                <div class="title">DAILY COD CLOSING REPORT</div>
                <div>Received date : {{ $from->format('d/m/Y') }} to {{ $until->format('d/m/Y') }}</div>
            </td>
            <td class="right">Printed : {{ now()->format('d/m/Y H:i') }}</td>
        </tr>
    </table>

    <table class="rows">
        <thead>
            <tr>
                <th>Rec. Date &amp; Time</th>
                <th>Paid by</th>
                <th>Lorry No.</th>
                <th>Driver</th>
                <th class="right">CSNs</th>
                <th class="right">Amount</th>
                <th class="right">Receipt Amount</th>
                <th>Payment Voucher</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($groups as $method => $handIns)
                @foreach ($handIns as $handIn)
                    <tr>
                        <td>{{ $handIn->created_at?->format('d/m/Y H:i') }}</td>
                        <td>{{ strtoupper($handIn->methodLabel()) }}</td>
                        <td>{{ $handIn->lorry_no ?: '—' }}</td>
                        <td>{{ $handIn->driver?->name ?? '—' }}</td>
                        <td class="right">{{ $handIn->csn_count }}</td>
                        <td class="right">{{ number_format((float) $handIn->expected_amount, 2) }}</td>
                        <td class="right">{{ number_format((float) $handIn->received_amount, 2) }}</td>
                        <td>@if ((float) $handIn->shortage_amount > 0){{ $handIn->paymentVoucher?->number ?? '—' }} ({{ number_format((float) $handIn->shortage_amount, 2) }})@endif</td>
                    </tr>
                @endforeach
                <tr class="sum">
                    <td colspan="4" class="right">TOTAL {{ strtoupper(\App\Domains\Billing\Models\CodHandIn::METHODS[$method]) }} :</td>
                    <td class="right">{{ $handIns->sum('csn_count') }}</td>
                    <td class="right">{{ number_format((float) $handIns->sum('expected_amount'), 2) }}</td>
                    <td class="right">{{ number_format((float) $handIns->sum('received_amount'), 2) }}</td>
                    <td></td>
                </tr>
            @empty
                <tr><td colspan="8">No COD hand-in received.</td></tr>
            @endforelse
            <tr class="grand">
                <td colspan="4" class="right">Total ({{ $summary['count'] }} {{ $summary['count'] === 1 ? 'lorry' : 'lorries' }}) :</td>
                <td></td>
                <td class="right">{{ number_format($summary['expected'], 2) }}</td>
                <td class="right">{{ number_format($summary['total'], 2) }}</td>
                <td></td>
            </tr>
        </tbody>
    </table>

    <table class="totals">
        <tr><th>Summary</th><th class="right">Lorries</th><th class="right">Amount (RM)</th></tr>
        @foreach ($summary['groups'] as $group)
            <tr><td>{{ $group['label'] }}</td><td class="right">{{ $group['count'] }}</td><td class="right">{{ number_format($group['amount'], 2) }}</td></tr>
        @endforeach
        <tr><th>Total received</th><th class="right">{{ $summary['count'] }}</th><th class="right">{{ number_format($summary['total'], 2) }}</th></tr>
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
