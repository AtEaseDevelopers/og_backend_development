{{-- The orders of a list (Overview, My Orders) as the client's design shows them (user, 3 Dec 2026): the order with the
     customer's own reference and date, the route, one status, the amount and the one thing to do next. $rows are
     PortalOrderRow rows. --}}
@once
<style>
    .row-menu-cell { text-align: center; width: 1%; }
    .row-menu { position: relative; display: inline-block; }
    .row-menu > summary { list-style: none; cursor: pointer; width: 2rem; height: 2rem; display: grid; place-items: center; border-radius: 999px; color: var(--ink); }
    .row-menu > summary::-webkit-details-marker { display: none; }
    .row-menu > summary:hover, .row-menu[open] > summary { background: rgba(15,23,42,.08); }
    .row-menu > summary svg { width: 1.25rem; height: 1.25rem; }
    .row-menu-list { position: fixed; z-index: 60; min-width: 11rem; padding: .3rem; background: #fff; border: 1px solid var(--line); border-radius: .6rem; box-shadow: 0 10px 25px rgba(15,23,42,.14); text-align: left; }
    .row-menu-list a { display: block; padding: .5rem .7rem; border-radius: .4rem; color: var(--ink); font-weight: 600; font-size: .85rem; text-decoration: none; white-space: nowrap; }
    .row-menu-list a:hover { background: rgba(15,23,42,.06); }
    /* which consignment, when an order has several (user, 24 Dec 2026): its number as a tag beside "Track delivery" */
    .row-menu-list a { display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
    .row-menu-tag { padding: .1rem .5rem; border-radius: 999px; background: #dbeafe; color: #1e40af; font-size: .72rem; font-weight: 700; letter-spacing: .01em; }
</style>
<script>
    // one menu open at a time; a click elsewhere or Escape closes it
    document.addEventListener('click', function (e) {
        document.querySelectorAll('details.row-menu[open]').forEach(function (d) { if (! d.contains(e.target)) d.removeAttribute('open'); });
    });
    // the menu is placed on the screen itself, so the table's own scrolling does not cut it off: under the dots, or
    // above them when there is no room below; scrolling closes it
    document.addEventListener('toggle', function (e) {
        var d = e.target;
        if (! d.matches || ! d.matches('details.row-menu') || ! d.open) return;
        var dots = d.querySelector('summary').getBoundingClientRect(), list = d.querySelector('.row-menu-list');
        var below = dots.bottom + 4 + list.offsetHeight <= window.innerHeight - 8;
        list.style.top = (below ? dots.bottom + 4 : Math.max(8, dots.top - 4 - list.offsetHeight)) + 'px';
        list.style.right = Math.max(8, window.innerWidth - dots.right) + 'px';
    }, true);
    document.addEventListener('scroll', function () {
        document.querySelectorAll('details.row-menu[open]').forEach(function (d) { d.removeAttribute('open'); });
    }, true);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('details.row-menu[open]').forEach(function (d) { d.removeAttribute('open'); });
    });
</script>
@endonce
<table>
    <thead><tr><th>Order</th><th>DO no.</th><th>CSN</th><th>Route</th><th>Status</th><th style="text-align:right">Amount</th><th>Action</th></tr></thead>
    <tbody>
    @forelse ($rows as $row)
        <tr @if ($row['old']) style="opacity:.6" @endif>
            <td>
                <span class="cell-main">{{ $row['number'] }}</span>
                <span class="cell-sub">{{ $row['date']?->format('d M Y') }}</span>
            </td>
            {{-- the customer's own DO number in a column of its own (client, 17 Dec 2026) --}}
            <td>{!! filled($row['reference']) ? e($row['reference']) : '<span class="muted">—</span>' !!}</td>
            {{-- the order's consignment notes, under each other (user, 19 Dec 2026); the first two, then how many more --}}
            <td style="white-space:nowrap">
                @forelse (array_slice($row['csns'] ?? [], 0, 2) as $csn)
                    <a href="{{ $csn['url'] }}" style="display:block">{{ $csn['number'] }}</a>
                @empty
                    <span class="muted">—</span>
                @endforelse
                @if (count($row['csns'] ?? []) > 2)<span class="cell-sub">+{{ count($row['csns']) - 2 }} more</span>@endif
            </td>
            <td>
                @if ($row['from'] || $row['to'])
                    {{ $row['from'] ?: '—' }}
                    <span class="cell-sub">→ {{ $row['to'] ?: '—' }}</span>
                @else
                    <span class="muted">—</span>
                @endif
            </td>
            <td>{!! \App\Support\PortalBadge::html($row['status']) !!}</td>
            <td style="text-align:right;white-space:nowrap">{!! $row['amount'] ? e($row['amount']) : '<span class="muted">Not priced yet</span>' !!}</td>
            {{-- three dots, then the row's links in a small menu (user, 24 Dec 2026) --}}
            <td class="row-menu-cell">
                @php $links = $row['actions'] ?? [$row['action']]; @endphp
                @if ($links === [])
                    <span class="muted">—</span>
                @else
                <details class="row-menu">
                    <summary aria-label="Actions for {{ $row['number'] }}" title="Actions"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.9"/><circle cx="12" cy="12" r="1.9"/><circle cx="12" cy="19" r="1.9"/></svg></summary>
                    <div class="row-menu-list">
                        @foreach ($links as $link)
                            <a href="{{ $link['url'] }}" @if ($link['new_tab']) target="_blank" rel="noopener" title="Opens the PDF to view or print" @endif><span style="display:inline-flex;align-items:center;gap:.4rem">@if ($link['new_tab'])<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:1.05rem;height:1.05rem;flex:none"><path d="M7 9V3h10v6"/><path d="M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><path d="M7 14h10v7H7z"/></svg>@endif{{ $link['label'] }}</span>@if (filled($link['tag'] ?? null))<span class="row-menu-tag">{{ $link['tag'] }}</span>@endif</a>
                        @endforeach
                    </div>
                </details>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="7" class="muted">{{ $empty ?? 'No orders yet. Click "+ New order" to send your first one.' }}</td></tr>
    @endforelse
    </tbody>
</table>
