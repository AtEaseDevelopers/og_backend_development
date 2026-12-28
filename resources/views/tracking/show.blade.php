@extends('layouts.portal')

@section('title', 'Track '.$deliveryOrder->number)
@section('wide', '1')

@section('content')
{{-- The public tracking page of a delivery (the link / QR code given to the receiver): the steps of the consignment and
     where it is now, what has happened, and the delivery's details (user, 3 Dec 2026: it was a list of six lines). --}}
@php
    $tone = \App\Support\PortalBadge::html(['label' => $leg['status'], 'tone' => $leg['tone']]);
@endphp
<div class="page-head" style="align-items:center">
    <div>
        <h1>Shipment tracking</h1>
        <p class="page-sub">Consignment {{ $csn?->number ?? '—' }} · Delivery order {{ $deliveryOrder->number }}</p>
    </div>
    <div>{!! $tone !!}</div>
</div>

@if ($timeline !== [])
    @include('portal.partials.timeline', ['timeline' => $timeline, 'part' => 'progress'])
@endif

<div class="card">
    <h3>Delivery details</h3>
    <div class="grid-info">
        <div><span class="muted">Consignor</span><br>{{ $deliveryOrder->sourceBranch?->name ?? '—' }}</div>
        <div><span class="muted">Deliver to</span><br>{{ $csn?->consignee_name ?: '—' }}<br><span class="muted" style="font-size:.88rem">{{ $csn?->delivery_address }}</span></div>
        <div><span class="muted">Lorry</span><br>{{ $leg['lorry'] ?: 'Not assigned yet' }}</div>
        <div><span class="muted">Driver</span><br>{{ $leg['driver'] ?: 'Not assigned yet' }}
            {{-- the driver's contact number, to call from a phone (user, 3 Dec 2026) --}}
            @if ($leg['driver'] && $leg['driver_phone'])<br><a href="tel:{{ preg_replace('/[^0-9+]/', '', $leg['driver_phone']) }}" style="font-weight:700;text-decoration:none">{{ $leg['driver_phone'] }}</a>@endif
        </div>
        {{-- the attendant with the driver, and their number (user, 3 Dec 2026); left out when the driver has none --}}
        @if ($leg['attendant'])
            <div><span class="muted">Attendant</span><br>{{ $leg['attendant'] }}
                @if ($leg['attendant_phone'])<br><a href="tel:{{ preg_replace('/[^0-9+]/', '', $leg['attendant_phone']) }}" style="font-weight:700;text-decoration:none">{{ $leg['attendant_phone'] }}</a>@endif
            </div>
        @endif
    </div>

    @if ($leg['pod'])
        <div class="flash" style="margin:1rem 0 0">
            <strong>Delivered</strong>@if ($leg['pod']['delivered_at']) on {{ $leg['pod']['delivered_at'] }}@endif
            @if ($leg['pod']['recipient']) · received by {{ $leg['pod']['recipient'] }}@endif
            @if ($leg['pod']['remarks'])<div class="muted" style="margin-top:.25rem">{{ $leg['pod']['remarks'] }}</div>@endif
        </div>
    @endif

    @if ($leg['failure'])
        <div class="card errors" style="margin:1rem 0 0">
            <strong>Delivery failed</strong>@if ($leg['failure']['failed_at']) on {{ $leg['failure']['failed_at'] }}@endif
            <div>{{ collect([$leg['failure']['reason'], $leg['failure']['remarks']])->filter()->implode(' · ') }}</div>
        </div>
    @endif
</div>

{{-- Tracking details as the last section (user, 19 Dec 2026) --}}
@if ($timeline !== [])
    @include('portal.partials.timeline', ['timeline' => $timeline, 'part' => 'history'])
@endif
@endsection
