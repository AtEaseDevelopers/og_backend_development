@extends('layouts.portal')

@section('title', 'Deliveries')

@section('content')
{{-- "Deliveries" of the client's portal design (user, 3 Dec 2026): the consignments with their receiver, one status
     and Track delivery, without opening the order. The status and date filters are under More filters. --}}
@php $more = filled($filters['status'] ?? null) || filled($filters['from'] ?? null) || filled($filters['to'] ?? null); @endphp
<div class="page-head">
    <div>
        <h1>Deliveries</h1>
        <p class="page-sub">Track your consignments without opening the full order.</p>
    </div>
</div>

<form class="filters" method="GET" style="display:block">
    <div style="display:flex;gap:.75rem;align-items:center;margin-bottom:.9rem">
        <input type="search" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Search consignment number or receiver" style="margin:0;flex:1;min-width:0" aria-label="Search deliveries">
        <button type="button" class="secondary" onclick="const box = document.getElementById('og-more-filters'); box.hidden = ! box.hidden;" style="flex:none">More filters</button>
    </div>
    <div class="card" id="og-more-filters" @if (! $more) hidden @endif>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:0 1rem;align-items:end">
            <div><label>Status</label>
                <select name="status">
                    <option value="">All statuses</option>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div><label>From date</label><input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></div>
            <div><label>To date</label><input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></div>
            <div style="margin-bottom:.9rem"><a class="btn secondary" href="{{ route('portal.csns.index') }}">Clear filters</a></div>
        </div>
    </div>
    <noscript><button type="submit">Filter</button></noscript>
</form>

<div class="card card-table">
    <div class="table-scroll">
    <table>
        <thead><tr><th>Consignment</th><th>DO no.</th><th>Receiver / destination</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        @forelse ($csns as $csn)
            @php
                // one status in the customer's words: arranged -> on the way -> delivered
                $value = $csn->status instanceof \BackedEnum ? $csn->status->value : (string) $csn->status;
                $status = match (true) {
                    $value === 'delivered' => ['label' => 'Delivered', 'tone' => 'green'],
                    $value === 'cancelled' => ['label' => 'Cancelled', 'tone' => 'stone'],
                    in_array($value, ['assigned', 'in_transit'], true) => ['label' => 'On the way', 'tone' => 'blue'],
                    default => ['label' => 'Delivery being arranged', 'tone' => 'stone'],
                };
            @endphp
            <tr>
                <td>
                    <span class="cell-main">{{ $csn->number }}</span>
                    <span class="cell-sub">{{ collect([$csn->created_at->format('d M Y'), $csn->quotation?->number])->filter()->implode(' · ') }}</span>
                </td>
                <td>{!! filled($csn->customer_do_number) ? e($csn->customer_do_number) : '<span class="muted">—</span>' !!}</td>
                <td>{{ $csn->consignee_name ?: '—' }}<span class="cell-sub">{{ $csn->delivery_city }}</span></td>
                <td>{!! \App\Support\PortalBadge::html($status) !!}</td>
                <td><a class="row-action" href="{{ route('portal.csns.show', $csn) }}">Track delivery</a></td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">No consignments match.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</div>
<div class="list-foot"><span>{{ $csns->total() }} {{ \Illuminate\Support\Str::plural('consignment', $csns->total()) }}</span>{{ $csns->links('portal.partials.pager') }}</div>
@endsection
