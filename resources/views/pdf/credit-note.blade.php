<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $note->number }}</title>
    {{-- Credit Note against an invoice (client, 6 Dec 2026): goods returned and the invoice amount changes. --}}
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
        .label { color: #6b7280; width: 110px; }
        .items { width: 100%; border-collapse: collapse; }
        .items th, .items td { border: 1px solid #111827; padding: 6px 8px; }
        .items th { background: #f3f4f6; text-align: left; }
        .right { text-align: right; }
        .totals { width: 44%; margin-left: 56%; border-collapse: collapse; margin-top: 8px; }
        .totals td { border: 1px solid #111827; padding: 5px 8px; }
        .sign { margin-top: 60px; width: 220px; border-top: 1px solid #111827; padding-top: 4px; text-align: center; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $letterhead['company_name'] }}</div>
                @if ($letterhead['reg_no'])<div class="muted">({{ $letterhead['reg_no'] }})</div>@endif
                @if ($letterhead['address'])<div class="muted">{!! nl2br(e($letterhead['address'])) !!}</div>@endif
                @if ($letterhead['phone'])<div class="muted">Tel: {{ $letterhead['phone'] }}</div>@endif
                @if ($letterhead['sst_no'])<div class="muted">SST / TIN: {{ $letterhead['sst_no'] }}</div>@endif
            </td>
            <td>
                <div class="doc-title">CREDIT NOTE</div>
                <div class="doc-no">{{ $note->number }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td style="width:55%">
                <table>
                    <tr><td class="label">Bill to</td><td><strong>{{ $customer?->company_name ?? '—' }}</strong></td></tr>
                    @if ($customer?->code)<tr><td class="label">A/C no.</td><td>{{ $customer->code }}</td></tr>@endif
                    @if ($customer?->brn)<tr><td class="label">Co. Reg.</td><td>{{ $customer->brn }}</td></tr>@endif
                    @if ($customer?->tin)<tr><td class="label">TIN</td><td>{{ $customer->tin }}</td></tr>@endif
                    @if ($customer?->address)<tr><td class="label">Address</td><td>{!! nl2br(e($customer->address)) !!}</td></tr>@endif
                </table>
            </td>
            <td>
                <table>
                    <tr><td class="label">Date</td><td><strong>{{ $note->credit_date?->format('d/m/Y') }}</strong></td></tr>
                    <tr><td class="label">Invoice no.</td><td><strong>{{ $invoice?->number ?? '—' }}</strong></td></tr>
                    @if ($invoice?->invoice_date)<tr><td class="label">Invoice date</td><td>{{ $invoice->invoice_date->format('d/m/Y') }}</td></tr>@endif
                    @if ($csn)<tr><td class="label">CSN no.</td><td>{{ $csn->number }}</td></tr>@endif
                    @if ($slip)<tr><td class="label">Goods Return Slip</td><td>{{ $slip->number }}</td></tr>@endif
                    @if ($note->einvoice_uuid)<tr><td class="label">e-Invoice UUID</td><td>{{ $note->einvoice_uuid }}</td></tr>@endif
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead><tr><th>Description</th><th class="right" style="width:120px">Amount (RM)</th></tr></thead>
        <tbody>
            <tr>
                <td>
                    {{ $note->reason }}
                    @if ($slip)<div class="muted" style="margin-top:3px">{{ $slip->itemsSummary() }}</div>@endif
                </td>
                <td class="right">{{ number_format((float) $note->subtotal, 2) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="totals">
        <tr><td>Sub total</td><td class="right">{{ number_format((float) $note->subtotal, 2) }}</td></tr>
        @if ((float) $note->tax_amount > 0)<tr><td>SST</td><td class="right">{{ number_format((float) $note->tax_amount, 2) }}</td></tr>@endif
        <tr><td><strong>Total credit</strong></td><td class="right"><strong>RM {{ number_format((float) $note->total_amount, 2) }}</strong></td></tr>
    </table>

    <p class="muted" style="margin-top:10px">{{ \App\Support\AmountInWords::ringgit((float) $note->total_amount) }}</p>
    <p>This amount is taken off invoice {{ $invoice?->number }}.@if ((float) $note->refund_amount > 0) RM {{ number_format((float) $note->refund_amount, 2) }} is paid back to the customer.@endif</p>

    {{-- no signature line (user, 10 Dec 2026): the credit note is computer generated --}}
    <p class="muted" style="margin-top:24px">This is a computer-generated credit note. No signature is required.</p>
</body>
</html>
