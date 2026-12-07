<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $slip->number }}</title>
    {{-- Goods Return Slip (client, 6 Dec 2026): the goods given back to the customer, for the customer to sign. No amounts. --}}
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
        .items { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .items th, .items td { border: 1px solid #111827; padding: 6px 8px; }
        .items th { background: #f3f4f6; text-align: left; }
        .right { text-align: right; }
        .box { border: 1px solid #111827; padding: 8px 10px; margin-bottom: 14px; min-height: 34px; }
        .signs { width: 100%; margin-top: 56px; }
        .signs td { width: 33%; padding: 0 12px; vertical-align: bottom; }
        .sign { border-top: 1px solid #111827; padding-top: 4px; text-align: center; }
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
            </td>
            <td>
                <div class="doc-title">GOODS RETURN SLIP</div>
                <div class="doc-no">{{ $slip->number }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td style="width:55%">
                <table>
                    <tr><td class="label">Customer</td><td><strong>{{ $customer?->company_name ?? $csn?->customer_name ?? '—' }}</strong></td></tr>
                    @if ($customer?->code)<tr><td class="label">A/C no.</td><td>{{ $customer->code }}</td></tr>@endif
                    <tr><td class="label">Consignor</td><td>{{ $csn?->consignor_name ?: '—' }}</td></tr>
                    <tr><td class="label">Consignee</td><td>{{ $csn?->consignee_name ?: '—' }}</td></tr>
                </table>
            </td>
            <td>
                <table>
                    <tr><td class="label">Return date</td><td><strong>{{ $slip->return_date?->format('d/m/Y') }}</strong></td></tr>
                    <tr><td class="label">CSN no.</td><td><strong>{{ $csn?->number ?? '—' }}</strong></td></tr>
                    @if ($csn?->customer_do_number)<tr><td class="label">Customer DO no.</td><td>{{ $csn->customer_do_number }}</td></tr>@endif
                    <tr><td class="label">Collected by</td><td>{{ $slip->collected_by ?: '—' }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead><tr><th style="width:32px">No.</th><th>Item</th><th class="right" style="width:110px">Qty returned</th><th class="right" style="width:110px">Qty on the CSN</th></tr></thead>
        <tbody>
            @foreach ($slip->items ?? [] as $n => $item)
                <tr>
                    <td>{{ $n + 1 }}</td>
                    <td>{{ $item['item_name'] ?? '' }}</td>
                    <td class="right">{{ \App\Domains\Billing\Actions\CreateGoodsReturnSlip::qty((float) ($item['quantity'] ?? 0)) }} {{ $item['uom'] ?? '' }}</td>
                    <td class="right">{{ \App\Domains\Billing\Actions\CreateGoodsReturnSlip::qty((float) ($item['of'] ?? 0)) }} {{ $item['uom'] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="muted" style="margin-bottom:3px">Reason</div>
    <div class="box">{{ $slip->reasonLabel() }}@if ($slip->remarks)<br>{!! nl2br(e($slip->remarks)) !!}@endif</div>

    <p>The goods listed above were returned to the customer in good order.</p>

    <table class="signs">
        <tr>
            <td><div class="sign">Issued by<br><span class="muted">{{ $slip->creator?->name ?? ' ' }}</span></div></td>
            <td><div class="sign">Collected by<br><span class="muted">Name / IC / Date</span></div></td>
            <td><div class="sign">Customer's chop &amp; signature<br><span class="muted">Date</span></div></td>
        </tr>
    </table>
</body>
</html>
