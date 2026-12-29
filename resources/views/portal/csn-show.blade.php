@extends('layouts.portal')

@section('title', $csn->number)

@section('content')
<div class="page-head">
    <div>
        <h1 style="margin-bottom:.25rem">{{ $csn->number }}</h1>
        <p class="muted" style="margin:0">{!! \App\Support\PortalBadge::csn($csn->status) !!}
            @if ($csn->quotation) · Order <strong>{{ $csn->quotation->orderNumber() }}</strong>@endif {{-- shown only, no link: there is no "View details" page to open any more (user, 24 Dec 2026) --}} {{-- the order form no., as on the admin CSN (user, 19 Dec 2026: it showed the quotation no.) --}}
            @if ($csn->customer_do_number) · Your DO {{ $csn->customer_do_number }}@endif
        </p>
    </div>
    @include('portal.partials.document-buttons', ['order' => $csn->quotation, 'back' => route('portal.csns.index')])
</div>

@include('portal.partials.timeline', ['timeline' => $timeline, 'part' => 'progress'])

<div class="card">
    <h3>Consignment</h3>
    <div class="grid-info">
        <div><span class="muted">Consignor</span><br>{{ $csn->consignor_name ?: ($csn->sourceBranch?->name ?? '—') }}<br><span class="muted">{{ $csn->consignor_address }}</span></div>
        {{-- the consignee with its address, as Consignor shows the consignor with its address (client, 24 Dec 2026) --}}
        @php $deliverTo = \App\Support\AddressNames::line($csn->delivery_address, $csn->delivery_postcode, $csn->delivery_city, $csn->delivery_state); @endphp
        <div><span class="muted">Deliver to</span><br>{{ $csn->consignee_name ?: '—' }}@if ($deliverTo !== '')<br><span class="muted">{{ $deliverTo }}</span>@endif @if ($csn->consignee_phone)<br><span class="muted">{{ $csn->consignee_phone }}</span>@endif</div>
        <div><span class="muted">Payment term</span><br>{!! \App\Support\PortalBadge::orderType($csn->order_type) !!}</div>
        @if ($csn->invoice)
            <div><span class="muted">Invoice</span><br><a href="{{ route('portal.documents.invoice', $csn->invoice) }}" target="_blank" rel="noopener">{{ $csn->invoice->number }}</a></div>
        @endif
    </div>
    @if ($csn->lines->isNotEmpty())
        <div class="table-scroll" style="margin-top:1rem">
        <table>
            <thead><tr><th>Item</th><th>Qty</th><th>UOM</th></tr></thead>
            <tbody>
            @foreach ($csn->lines as $line)
                <tr><td>{{ \App\Support\ItemLabel::of($line) }}</td><td>{{ rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.') }}</td><td>{{ \App\Support\QuantityLabel::unit($line->uom) ?? 'Unit' }}</td></tr>
            @endforeach
            </tbody>
        </table>
        </div>
    @endif
</div>

<h3 style="margin:1.5rem 0 .75rem">Your Delivery</h3>
@forelse ($deliveryOrders as $do)
    @include('portal.partials.delivery-order', ['do' => $do, 'showTracking' => true, 'hideNumber' => true, 'customerDo' => $csn->customer_do_number])
@empty
    <div class="card muted">This consignment has not been assigned to a lorry yet.</div>
@endforelse

{{-- Tracking details as the last section (user, 19 Dec 2026) --}}
@include('portal.partials.timeline', ['timeline' => $timeline, 'part' => 'history'])
@endsection
