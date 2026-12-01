@extends('layouts.portal')

@section('title', 'Dashboard')

@section('content')
<div class="page-head">
    <h1>Welcome, {{ auth()->user()->name }}</h1>
</div>

@if (! config('og.portal_full_menu'))
<div class="card">
    <h3 style="margin-top:0">Your submitted orders</h3>
    <p class="muted">O&amp;G reviews each order and contacts you with the quotation.</p>
    <div class="table-scroll">
    <table data-og-filter>
        <thead><tr><th>Reference</th><th>Submitted</th><th>Pickup date</th><th data-filter>Status</th></tr></thead>
        <tbody>
        @forelse ($enquiries as $enquiry)
            <tr>
                <td><strong>{{ $enquiry->order_number ?: $enquiry->reference_no }}</strong></td>
                <td>{{ $enquiry->created_at->format('d/m/Y H:i') }}</td>
                <td>{{ ($enquiry->pickupDate() ?? $enquiry->preferred_delivery_date)?->format('d/m/Y') ?? '—' }}</td>
                <td>{!! \App\Support\PortalBadge::enquiry($enquiry->status) !!}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="muted">No orders yet. Click "+ New order" to send your first one.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</div>
@else

{{-- colours and tags so the page reads at a glance (user, 1 Dec 2026: "so many text"): each figure has its colour, and
     the payment term, stage and delivery status are tags - amber = waiting, blue = in progress, green = done, red = stopped --}}
<style>
    .stat.og-stat { border-left-width: 4px; }
    .og-stat-amber { border-left-color: #f59e0b; } .og-stat-amber strong { color: #b45309; }
    .og-stat-blue { border-left-color: #3b82f6; } .og-stat-blue strong { color: #1d4ed8; }
    .og-stat-green { border-left-color: #22c55e; } .og-stat-green strong { color: #15803d; }
    .og-stat-red { border-left-color: #ef4444; } .og-stat-red strong { color: #b91c1c; }
    .og-stat-stone { border-left-color: #d6d3d1; }
    .og-recent td { vertical-align: middle; }
    .og-recent .og-no { font-weight: 700; }
    .og-recent .og-total { font-weight: 700; white-space: nowrap; }
    .og-recent tr.og-old td { opacity: .55; }
    .og-recent tr.og-new td { background: #fffbeb; }
</style>
<div class="stats">
    <a class="stat og-stat og-stat-{{ $counts['awaiting_you'] > 0 ? 'amber' : 'stone' }}" href="{{ route('portal.orders', ['status' => 'sent']) }}" style="text-decoration:none;color:inherit"><span class="muted">Quotations awaiting you</span><strong>{{ $counts['awaiting_you'] }}</strong></a>
    <a class="stat og-stat og-stat-{{ $counts['in_transit'] > 0 ? 'blue' : 'stone' }}" href="{{ route('portal.csns.index', ['status' => 'in_transit']) }}" style="text-decoration:none;color:inherit"><span class="muted">Deliveries on the way</span><strong>{{ $counts['in_transit'] }}</strong></a>
    <div class="stat og-stat og-stat-{{ $counts['delivered_30d'] > 0 ? 'green' : 'stone' }}"><span class="muted">Delivered (last 30 days)</span><strong>{{ $counts['delivered_30d'] }}</strong></div>
    <a class="stat og-stat og-stat-{{ $counts['outstanding'] > 0 ? 'red' : 'green' }}" href="{{ route('portal.statement') }}" style="text-decoration:none;color:inherit"><span class="muted">Outstanding balance</span><strong>RM {{ number_format($counts['outstanding'], 2) }}</strong></a>
</div>

<div class="card">
    <div class="page-head"><h3 style="margin:0">Recent orders</h3><a href="{{ route('portal.orders') }}">All orders →</a></div>
    <div class="table-scroll">
    <table class="og-recent" data-og-filter>
        <thead><tr><th>Number</th><th>Date</th><th data-filter>Type</th><th data-filter>Stage</th><th data-filter>Payment</th><th style="text-align:right">Total</th><th></th></tr></thead>
        <tbody>
        {{-- the newest ten: the order records, and the orders just submitted that have none yet (user, 1 Dec 2026) --}}
        @php
            $recent = collect($quotations)->map(fn ($q) => ['at' => $q->created_at, 'quotation' => $q])
                ->concat(collect($submitted ?? [])->map(fn ($e) => ['at' => $e->created_at, 'enquiry' => $e]))
                ->sortByDesc('at')->take(10)->values();
        @endphp
        @forelse ($recent as $entry)
            @if (isset($entry['enquiry']))
                @php
                    $enquiry = $entry['enquiry'];
                    $type = \App\Enums\OrderType::tryFrom((string) ($enquiry->order_type instanceof \BackedEnum ? $enquiry->order_type->value : $enquiry->order_type));
                @endphp
                <tr class="og-new">
                    <td class="og-no">{{ $enquiry->order_number ?: $enquiry->reference_no }}</td>
                    <td>{{ $enquiry->created_at->format('d/m/Y') }}</td>
                    <td>{!! \App\Support\PortalBadge::orderType($type) !!}</td>
                    <td>{!! \App\Support\PortalBadge::tag('Awaiting quotation', 'amber') !!}</td>
                    <td><span class="muted">—</span></td>
                    <td style="text-align:right"><span class="muted">Not priced yet</span></td>
                    <td><a href="{{ route('portal.enquiry.pdf', $enquiry) }}" target="_blank" rel="noopener">View</a></td>
                </tr>
                @continue
            @endif
            @php $quotation = $entry['quotation']; @endphp
            @php $orderType = $quotation->orderType(); @endphp
            <tr @class(['og-old' => \App\Support\PortalBadge::isOld($quotation->status)])>
                <td><span class="og-no">{{ $quotation->number }}</span> <span class="muted">v{{ $quotation->version }}</span></td>
                <td>{{ $quotation->created_at->format('d/m/Y') }}</td>
                <td>{!! \App\Support\PortalBadge::orderType($orderType) !!}</td>
                <td>{!! \App\Support\PortalBadge::stage($quotation->status) !!}</td>
                <td>{!! \App\Support\PortalBadge::html(\App\Support\PortalPaymentStatus::for($quotation)) !!}</td>
                <td style="text-align:right" class="og-total">RM {{ number_format($quotation->total_amount, 2) }}</td>
                <td><a href="{{ route('portal.quotations.show', $quotation) }}">View</a></td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">No orders yet. Submit an order form to get started.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</div>

<div class="card">
    <div class="page-head"><h3 style="margin:0">Recent deliveries</h3><a href="{{ route('portal.csns.index') }}">All deliveries →</a></div>
    <div class="table-scroll">
    <table data-og-filter>
        <thead><tr><th>Consignment note</th><th>Consignee</th><th data-filter>Status</th><th></th></tr></thead>
        <tbody>
        @forelse ($csns as $csn)
            <tr>
                <td><strong>{{ $csn->number }}</strong></td>
                <td>{{ $csn->consignee_name ?: '—' }}</td>
                <td>{!! \App\Support\PortalBadge::csn($csn->status) !!}</td>
                <td><a href="{{ route('portal.csns.show', $csn) }}">Track</a></td>
            </tr>
        @empty
            <tr><td colspan="4" class="muted">No deliveries yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</div>

@if (($enquiries ?? collect())->isNotEmpty())
<div class="card">
    <div class="page-head"><h3 style="margin:0">Submitted orders awaiting quotation</h3></div>
    <div class="table-scroll">
    <table data-og-filter>
        <thead><tr><th>Reference</th><th>Submitted</th><th data-filter>Status</th></tr></thead>
        <tbody>
        @foreach ($enquiries as $enquiry)
            <tr>
                <td><a href="{{ route('portal.enquiry.pdf', $enquiry) }}" target="_blank" rel="noopener"><strong>{{ $enquiry->order_number ?: $enquiry->reference_no }}</strong></a></td>
                <td>{{ $enquiry->created_at->format('d/m/Y H:i') }}</td>
                <td>{!! \App\Support\PortalBadge::enquiry($enquiry->status) !!}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</div>
@endif
@endif
@endsection
