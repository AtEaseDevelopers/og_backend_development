{{-- The order's documents as buttons at the top right of a details page (client via user, 30 Dec 2026: they were only
     in the three-dot menu of the list): the order form, the proforma invoice, each invoice / cash bill - each opens
     its PDF in a new tab - then Back. $order may be null (a delivery with no order). --}}
<div style="display:flex;flex-wrap:wrap;justify-content:flex-end;align-items:center;gap:.5rem">
    @foreach ($order ? \App\Support\PortalOrderRow::documents($order) : [] as $link)
        <a class="btn secondary" href="{{ $link['url'] }}" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:.4rem" title="Opens the PDF to view or print"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:1.05rem;height:1.05rem;flex:none"><path d="M7 9V3h10v6"/><path d="M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><path d="M7 14h10v7H7z"/></svg>{{ $link['label'] }}@if (filled($link['tag'] ?? null)) {{ $link['tag'] }}@endif</a>
    @endforeach
    <a class="btn secondary" href="{{ $back }}">← Back</a>
</div>
