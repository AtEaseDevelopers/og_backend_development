@extends('layouts.portal')

@section('title', 'My Orders')

@section('content')
{{-- "My Orders" of the client's portal design (user, 3 Dec 2026): a search box with More filters, the tabs, and one
     row an order with one status and the next thing to do. The list follows the filters by itself (2 Dec 2026). --}}
@php
    $more = filled($filters['from'] ?? null) || filled($filters['to'] ?? null) || filled($filters['type'] ?? null);
    $tabUrl = fn (string $key) => route('portal.orders', array_filter(array_merge(request()->except(['page', 'tab']), ['tab' => $key])));
@endphp
<div class="page-head">
    <div>
        <h1>My Orders</h1>
        <p class="page-sub">Find quotations, payment requests and your order history.</p>
    </div>
    <a class="btn" href="{{ route('portal.enquiry.create') }}">+ New order</a>
</div>

<form class="filters og-order-filters" method="GET" style="display:block">
    @if ($tab !== '')<input type="hidden" name="tab" value="{{ $tab }}">@endif
    <div style="display:flex;gap:.75rem;align-items:center;margin-bottom:.9rem">
        <input type="search" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Search order, CSN, DO reference or destination" style="margin:0;flex:1;min-width:0" aria-label="Search orders">
        <button type="button" class="secondary" onclick="const box = document.getElementById('og-more-filters'); box.hidden = ! box.hidden;" style="flex:none">More filters</button>
    </div>
    <div class="card" id="og-more-filters" @if (! $more) hidden @endif>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:0 1rem;align-items:end">
            <div><label>From date</label><input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></div>
            <div><label>To date</label><input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></div>
            <div><label>Payment type</label>
                <select name="type">
                    <option value="">All payment types</option>
                    @foreach ($types as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['type'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div style="margin-bottom:.9rem"><a class="btn secondary" href="{{ route('portal.orders', array_filter(['tab' => $tab])) }}">Clear filters</a></div>
        </div>
    </div>
    <noscript><button type="submit">Filter</button></noscript>
</form>

<div class="tabs">
    <a href="{{ $tabUrl('') }}" @class(['active' => $tab === ''])>All orders</a>
    @foreach (\App\Support\PortalOrderRow::GROUPS as $key => $label)
        <a href="{{ $tabUrl($key) }}" @class(['active' => $tab === $key])>{{ $label }}@if (in_array($key, \App\Support\PortalOrderRow::TO_DO, true) && ($counts[$key] ?? 0) > 0) ({{ $counts[$key] }})@endif</a>
    @endforeach
</div>

<div class="card card-table">
    <div class="table-scroll">
        @include('portal.partials.order-rows', ['rows' => $orders, 'empty' => 'No orders match.'])
    </div>
</div>
<div class="list-foot"><span>{{ $orders->total() }} {{ \Illuminate\Support\Str::plural('order', $orders->total()) }}</span>{{ $orders->links('portal.partials.pager') }}</div>
@endsection
