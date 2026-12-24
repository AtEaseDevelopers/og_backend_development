<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $note->number }}</title>
    {{-- Refund Note (client, 18 Dec 2026: it could not be viewed or printed again); black only, as every printed PDF --}}
    <style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #000; }
        .head { width: 100%; border-bottom: 2px solid #000; padding-bottom: 8px; margin-bottom: 14px; }
        .head td { vertical-align: top; }
        .company { font-size: 14px; font-weight: bold; }
        .doc-title { font-size: 18px; font-weight: bold; text-align: right; letter-spacing: .04em; }
        .doc-no { text-align: right; font-size: 12px; font-weight: bold; margin-top: 4px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        .meta td { padding: 3px 0; vertical-align: top; }
        .label { width: 120px; }
        .items { width: 100%; border-collapse: collapse; }
        .items th, .items td { border: 1px solid #000; padding: 6px 8px; }
        .items th { text-align: left; }
        .right { text-align: right; }
        /* the signing box of the consignment note (client, 18 Dec 2026) */
        .sign { width: 62%; border-collapse: collapse; margin-top: 28px; }
        .sign td { border: 1px solid #000; vertical-align: bottom; padding: 8px 10px; height: 110px; }
        .sign .chop { width: 50%; text-align: center; }
        .sign .dots { border-top: 1px dotted #000; margin: 0 8px 8px; }
        .sign .who { vertical-align: middle; }
        .sign .who div { margin: 9px 0; }
        .sign .line { display: inline-block; width: 120px; border-bottom: 1px solid #000; }
    </style>
</head>
<body>
    {{-- the CSN no. at the top, and the order's Goods Return Slips under the money, above the signing box (user, 19 Dec 2026) --}}
    @php $customer = $note->customer; $order = $note->quotation; $csns = $note->consignmentNotes(); $slips = $note->goodsReturnSlips(); @endphp
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $letterhead['company_name'] }}</div>
                @if ($letterhead['reg_no'])<div>({{ $letterhead['reg_no'] }})</div>@endif
                @if ($letterhead['address'])<div>{!! nl2br(e($letterhead['address'])) !!}</div>@endif
                @if ($letterhead['phone'])<div>Tel: {{ $letterhead['phone'] }}</div>@endif
                @if ($letterhead['sst_no'])<div>SST / TIN: {{ $letterhead['sst_no'] }}</div>@endif
            </td>
            <td>
                <div class="doc-title">REFUND NOTE</div>
                <div class="doc-no">{{ $note->number }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td style="width:55%">
                <table>
                    <tr><td class="label">Refund to</td><td><strong>{{ $customer?->company_name ?? '—' }}</strong></td></tr>
                    @if ($customer?->code)<tr><td class="label">A/C no.</td><td>{{ $customer->code }}</td></tr>@endif
                    @if ($customer?->address)<tr><td class="label">Address</td><td>{!! nl2br(e($customer->fullAddress())) !!}</td></tr>@endif
                    @if ($note->bank_account)<tr><td class="label">Refund bank account</td><td>{{ $note->bank_account }}</td></tr>@endif
                </table>
            </td>
            <td>
                <table>
                    <tr><td class="label">Date</td><td><strong>{{ $note->created_at?->format('d/m/Y') }}</strong></td></tr>
                    @if ($order)<tr><td class="label">Order no.</td><td>{{ $order->orderNumber() ?: $order->number }}</td></tr>@endif
                    @if ($csns->isNotEmpty())<tr><td class="label">CSN no.</td><td>{{ $csns->pluck('number')->implode(', ') }}</td></tr>@endif
                    @if ($note->invoice)<tr><td class="label">Bill no.</td><td>{{ $note->invoice->number }}</td></tr>@endif
                    @if ($note->knock_off_invoice_number)<tr><td class="label">Knock-off invoice</td><td>{{ $note->knock_off_invoice_number }}</td></tr>@endif
                    <tr><td class="label">Status</td><td>{{ $note->isCompleted() ? 'Completed'.($note->completed_at ? ' '.$note->completed_at->format('d/m/Y') : '') : 'Draft' }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead><tr><th>Description</th><th class="right" style="width:120px">Amount (RM)</th></tr></thead>
        <tbody>
            <tr>
                <td>Refund{{ $note->remarks ? ': '.$note->remarks : '' }}</td>
                <td class="right">{{ number_format((float) $note->amount, 2) }}</td>
            </tr>
            <tr>
                <td class="right"><strong>Total refund</strong></td>
                <td class="right"><strong>RM {{ number_format((float) $note->amount, 2) }}</strong></td>
            </tr>
        </tbody>
    </table>

    <p style="margin-top:10px">{{ \App\Support\AmountInWords::ringgit((float) $note->amount) }}</p>
    @if ($note->creator)<p>Prepared by: {{ $note->creator->name }}</p>@endif

    @if ($slips->isNotEmpty())
        <p style="margin:18px 0 6px"><strong>Goods returned</strong></p>
        <table class="items">
            <thead><tr><th style="width:110px">Return slip no.</th><th style="width:95px">CSN no.</th><th>Items returned</th><th style="width:70px">Date</th><th style="width:130px">Reason</th></tr></thead>
            <tbody>
                @foreach ($slips as $slip)
                    <tr>
                        <td>{{ $slip->number }}</td>
                        <td>{{ $slip->consignmentNote?->number ?? '—' }}</td>
                        <td>
                            @foreach ($slip->items ?? [] as $item)
                                <div>{{ \App\Domains\Billing\Actions\CreateGoodsReturnSlip::qty((float) ($item['quantity'] ?? 0)) }} {{ $item['uom'] ?? '' }} · {{ $item['item_name'] ?? '' }}</div>
                            @endforeach
                            @if ($slip->collected_by)<div>Collected by: {{ $slip->collected_by }}</div>@endif
                        </td>
                        <td>{{ $slip->return_date ? \Illuminate\Support\Carbon::parse($slip->return_date)->format('d/m/Y') : '—' }}</td>
                        <td>{{ $slip->reasonLabel() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="sign">
        <tr>
            <td class="chop"><div class="dots"></div>Please Chop, Sign &amp; Return.</td>
            <td class="who">
                <div>Name : <span class="line">&nbsp;</span></div>
                <div>NRIC : <span class="line">&nbsp;</span></div>
                <div>Date : <span class="line">&nbsp;</span></div>
            </td>
        </tr>
    </table>
</body>
</html>
