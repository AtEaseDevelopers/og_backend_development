@extends('layouts.portal')

@section('title', 'Overview')

@section('content')
<div class="page-head">
    <div>
        <h1>Your overview</h1>
        <p class="page-sub">See what needs your attention and follow your deliveries.</p>
    </div>
    <a class="btn" href="{{ route('portal.enquiry.create') }}">+ New order</a>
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

{{-- The Overview of the client's portal design (user, 3 Dec 2026): what needs the customer, the deliveries on the
     way and what is to be paid; then the latest orders, one row each with one status and the next thing to do. The
     deliveries and the order forms not priced yet are on their own pages (Deliveries, My Orders); a form not priced
     yet also shows here as "Awaiting quotation". --}}
<div class="stats">
    <a class="stat" href="{{ route('portal.orders', ['tab' => $overview['quote'] > 0 ? 'quote' : 'payment']) }}">
        <span class="stat-label">Needs your attention</span>
        <strong style="color:{{ $overview['attention'] > 0 ? 'var(--accent)' : 'inherit' }}">{{ $overview['attention'] }}</strong>
        <span class="stat-note">Orders to review or pay</span>
    </a>
    <a class="stat" href="{{ route('portal.csns.index') }}">
        <span class="stat-label">Active deliveries</span>
        <strong style="color:{{ $counts['in_transit'] > 0 ? '#1d4ed8' : 'inherit' }}">{{ $counts['in_transit'] }}</strong>
        <span class="stat-note">Shipments in progress</span>
    </a>
    <a class="stat" href="{{ route('portal.orders', ['tab' => 'payment']) }}">
        <span class="stat-label">Payment to complete</span>
        <strong>RM {{ number_format($overview['to_pay'], 2) }}</strong>
        <span class="stat-note">Awaiting your payment</span>
    </a>
    {{-- a credit customer's balance (the Statement tab of Billing & Documents) --}}
    @if ($counts['outstanding'] > 0)
        <a class="stat" href="{{ route('portal.statement') }}">
            <span class="stat-label">Outstanding balance</span>
            <strong style="color:#b91c1c">RM {{ number_format($counts['outstanding'], 2) }}</strong>
            <span class="stat-note">Unpaid invoices</span>
        </a>
    @endif
</div>

{{-- the credit account, as each order's page showed it (user, 24 Dec 2026): the same for every order, so once here --}}
@if ($credit ?? null)
    <div class="card">
        <h3 style="margin-top:0">Credit account</h3>
        <div class="grid-info">
            <div><span class="muted">Credit limit</span><br><strong>{{ $credit['limit'] > 0 ? 'RM '.number_format($credit['limit'], 2) : 'Not set' }}</strong></div>
            <div><span class="muted">Outstanding</span><br><strong>RM {{ number_format($credit['outstanding'], 2) }}</strong></div>
            @if ($credit['available'] !== null)<div><span class="muted">Available</span><br><strong style="{{ $credit['available'] < 0 ? 'color:#b91c1c' : '' }}">RM {{ number_format($credit['available'], 2) }}</strong></div>@endif
            <div><span class="muted">Credit term</span><br><strong>{{ $credit['term_days'] ? $credit['term_days'].' days' : '—' }}</strong></div>
            <div><span class="muted">Overdue invoices</span><br><strong style="{{ $credit['overdue_invoices'] ? 'color:#b91c1c' : '' }}">{{ $credit['overdue_invoices'] }}</strong></div>
        </div>
    </div>
@endif

@php
    $rows = collect($quotations)->map(fn ($q) => \App\Support\PortalOrderRow::forQuotation($q))
        ->concat(collect($submitted ?? [])->map(fn ($e) => \App\Support\PortalOrderRow::forEnquiry($e)))
        ->sortByDesc('date')->take(8)->values();
@endphp
<div class="page-head" style="align-items:center;margin-bottom:.75rem">
    <h2 style="margin:0;font-size:1.15rem">Recent orders</h2>
    <a href="{{ route('portal.orders') }}" style="font-weight:700;text-decoration:none">View all orders →</a>
</div>
<div class="card card-table">
    <div class="table-scroll">
        @include('portal.partials.order-rows', ['rows' => $rows])
    </div>
</div>
<div class="list-foot"><span>Showing your latest {{ $rows->count() }} {{ \Illuminate\Support\Str::plural('order', $rows->count()) }}</span><span>Full history is available in My Orders</span></div>
@endif
@endsection
