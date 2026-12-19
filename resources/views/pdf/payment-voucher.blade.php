<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $voucher->number }}</title>
    {{-- Payment Voucher of a COD shortage (user, 10 Dec 2026): what the driver should have handed over, what was
         received, and the difference the voucher is for. --}}
    <style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #111827; }
        .head { width: 100%; border-bottom: 2px solid #111827; padding-bottom: 8px; margin-bottom: 14px; }
        .head td { vertical-align: top; }
        .company { font-size: 14px; font-weight: bold; }
        .muted { color: #6b7280; }
        .doc-title { font-size: 18px; font-weight: bold; text-align: right; letter-spacing: .04em; }
        .doc-no { text-align: right; font-size: 12px; font-weight: bold; margin-top: 4px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        .meta td { padding: 3px 0; vertical-align: top; }
        .label { color: #6b7280; width: 130px; }
        .items { width: 100%; border-collapse: collapse; }
        .items th, .items td { border: 1px solid #111827; padding: 6px 8px; }
        .items th { background: #f3f4f6; text-align: left; }
        .right { text-align: right; }
        .signs { width: 100%; margin-top: 70px; border-collapse: collapse; }
        .signs td { width: 33%; padding: 0 14px; text-align: center; }
        .signs div { border-top: 1px solid #111827; padding-top: 4px; }
    </style>
</head>
<body>
    @php
        $payment = $voucher->payment;
        $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
    @endphp
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $letterhead['company_name'] }}</div>
                @if ($letterhead['reg_no'])<div class="muted">({{ $letterhead['reg_no'] }})</div>@endif
                @if ($letterhead['address'])<div>{{ $letterhead['address'] }}</div>@endif
                @if ($letterhead['phone'])<div>Tel: {{ $letterhead['phone'] }}</div>@endif
            </td>
            <td style="width:38%">
                <div class="doc-title">PAYMENT VOUCHER</div>
                <div class="doc-no">{{ $voucher->number }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr><td class="label">Date</td><td>{{ $voucher->dateShown()?->format('d/m/Y') }}</td></tr>
        <tr><td class="label">{{ $voucher->driver ? 'Driver / employee' : 'Pay to' }}</td><td>{{ $voucher->payeeName() ?? '—' }}</td></tr>
        {{-- a lorry's COD hand-in (19 Dec 2026): the lorry and the CSNs it brought back --}}
        @if ($voucher->codHandIn)
            <tr><td class="label">Lorry</td><td>{{ $voucher->codHandIn->lorry_no }}@if ($voucher->codHandIn->lorry_company) · {{ $voucher->codHandIn->lorry_company }}@endif</td></tr>
            <tr><td class="label">CSN no.</td><td>{{ $voucher->codHandIn->payments->map(fn ($p) => $p->consignmentNote?->number)->filter()->implode(', ') }}</td></tr>
        @endif
        @if ($payment?->quotation)<tr><td class="label">Order no.</td><td>{{ $payment->quotation->orderNumber() }}</td></tr>@endif
        @if ($payment?->consignmentNote)<tr><td class="label">CSN no.</td><td>{{ $payment->consignmentNote->number }}</td></tr>@endif
        @if ($payment?->customer)<tr><td class="label">Customer</td><td>{{ $payment->customer->company_name }}</td></tr>@endif
        @if ($voucher->employeeLoan)<tr><td class="label">Employee loan</td><td>Recorded on {{ $voucher->employeeLoan->loan_date?->format('d/m/Y') }}</td></tr>@endif
    </table>

    <table class="items">
        <thead><tr><th>Description</th><th class="right" style="width:26%">Amount</th></tr></thead>
        <tbody>
            @if ($voucher->expected_amount !== null)
                <tr><td>COD amount to be collected</td><td class="right">{{ $rm($voucher->expected_amount) }}</td></tr>
                <tr><td>Amount handed over by the driver</td><td class="right">{{ $rm($voucher->received_amount) }}</td></tr>
            @endif
            <tr><td><strong>{{ $voucher->reason ?: 'COD shortage' }}</strong></td><td class="right"><strong>{{ $rm($voucher->amount) }}</strong></td></tr>
        </tbody>
    </table>
    @if (filled($voucher->remarks))<div style="margin-top:8px">Remarks: {{ $voucher->remarks }}</div>@endif

    <table class="signs">
        <tr>
            <td><div>Prepared by</div></td>
            <td><div>Approved by</div></td>
            <td><div>Driver / employee's signature</div></td>
        </tr>
    </table>
</body>
</html>
