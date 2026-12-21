<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>COD Reconciliation</title>
    {{-- COD Reconciliation of one hand-in session (client, via user 19 Dec 2026): a section a lorry. Black only. --}}
    <style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #000; }
        .head { width: 100%; border-bottom: 2px solid #000; padding-bottom: 8px; margin-bottom: 12px; }
        .head td { vertical-align: top; }
        .company { font-size: 14px; font-weight: bold; }
        .doc-title { font-size: 17px; font-weight: bold; text-align: right; letter-spacing: .04em; }
        .doc-no { text-align: right; margin-top: 4px; }
        .lorry { margin-top: 14px; page-break-inside: avoid; }
        .lorry-title { font-size: 11.5px; font-weight: bold; border-bottom: 1px solid #000; padding-bottom: 3px; margin-bottom: 4px; }
        table.items { width: 100%; border-collapse: collapse; }
        .items th, .items td { border: 1px solid #000; padding: 4px 6px; }
        .items th { text-align: left; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .total { width: 100%; border-collapse: collapse; margin-top: 16px; }
        .total td { border: 1px solid #000; padding: 5px 6px; font-weight: bold; }
        .signs { width: 100%; margin-top: 60px; border-collapse: collapse; }
        .signs td { width: 33%; padding: 0 14px; text-align: center; }
        .signs div { border-top: 1px solid #000; padding-top: 4px; }
    </style>
</head>
<body>
    @php
        $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
        $first = $handIns->first();
    @endphp
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $letterhead['company_name'] }}</div>
                @if ($letterhead['reg_no'])<div>({{ $letterhead['reg_no'] }})</div>@endif
                @if ($letterhead['address'])<div>{{ $letterhead['address'] }}</div>@endif
                @if ($letterhead['phone'])<div>Tel: {{ $letterhead['phone'] }}</div>@endif
            </td>
            <td style="width:40%">
                <div class="doc-title">COD RECONCILIATION</div>
                <div class="doc-no">{{ $first->created_at?->format('d/m/Y H:i') }}</div>
                <div class="doc-no">Received by: {{ $first->receiver?->name ?? '—' }}</div>
            </td>
        </tr>
    </table>

    @foreach ($handIns as $handIn)
        <div class="lorry">
            <div class="lorry-title">
                Lorry {{ $handIn->lorry_no }}@if ($handIn->lorry_company) · {{ $handIn->lorry_company }}@endif · Driver: {{ $handIn->driver?->name ?? '—' }} · {{ $handIn->methodLabel() }}
            </div>
            <table class="items">
                <thead>
                    {{-- as the client's "Advance Taken Collection Listing" (22 Dec 2026): the CSN's own date (CSNs of several
                         days are handed in on one day), its route and its consignor / consignee --}}
                    <tr><th style="width:4%">No.</th><th style="width:16%">CSN / Order</th><th style="width:10%">CSN date</th><th style="width:19%">Customer</th><th style="width:13%">From / To</th><th>Consignor / Consignee</th><th class="right" style="width:12%">COD</th></tr>
                </thead>
                <tbody>
                    @foreach ($handIn->payments as $n => $payment)
                        <tr>
                            <td>{{ $n + 1 }}</td>
                            @php $csn = $payment->consignmentNote; @endphp
                            <td>{{ $csn?->number ?? '—' }}<br>{{ $payment->quotation?->orderNumber() ?? '' }}</td>
                            <td>{{ $csn?->issued_at?->format('d/m/Y') ?? $csn?->created_at?->format('d/m/Y') ?? '—' }}</td>
                            <td>{{ $payment->customer?->company_name ?? '—' }}</td>
                            <td>{{ $csn?->fromLocation?->name ?? '—' }}<br>{{ $csn?->toLocation?->name ?? '—' }}</td>
                            <td>{{ $csn?->consignor_name ?: '—' }}<br>{{ $csn?->consignee_name ?: '—' }}</td>
                            <td class="right">{{ $rm((float) $payment->amount + (float) $payment->shortage_amount) }}</td>
                        </tr>
                    @endforeach
                    <tr><td colspan="6" class="right bold">Should hand in ({{ $handIn->csn_count }} CSN{{ $handIn->csn_count > 1 ? 's' : '' }})</td><td class="right bold">{{ $rm($handIn->expected_amount) }}</td></tr>
                    <tr><td colspan="6" class="right bold">Received</td><td class="right bold">{{ $rm($handIn->received_amount) }}</td></tr>
                    @if ((float) $handIn->shortage_amount > 0)
                        <tr><td colspan="6" class="right bold">Short · Payment Voucher {{ $handIn->paymentVoucher?->number ?? '—' }}</td><td class="right bold">{{ $rm($handIn->shortage_amount) }}</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    @endforeach

    <table class="total">
        <tr>
            <td>{{ $handIns->count() }} lorr{{ $handIns->count() > 1 ? 'ies' : 'y' }} · {{ $handIns->sum('csn_count') }} CSN{{ $handIns->sum('csn_count') > 1 ? 's' : '' }}</td>
            <td class="right">Should hand in {{ $rm($handIns->sum('expected_amount')) }}</td>
            <td class="right">Received {{ $rm($handIns->sum('received_amount')) }}</td>
            <td class="right">Short {{ $rm($handIns->sum('shortage_amount')) }}</td>
        </tr>
    </table>
    @if (filled($first->remarks))<div style="margin-top:8px">Remarks: {{ $first->remarks }}</div>@endif

    <table class="signs">
        <tr>
            <td><div>Received by</div></td>
            <td><div>Checked by</div></td>
            <td><div>Driver's signature</div></td>
        </tr>
    </table>
</body>
</html>
