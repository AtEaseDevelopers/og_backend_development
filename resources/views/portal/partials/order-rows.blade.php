{{-- The orders of a list (Overview, My Orders) as the client's design shows them (user, 3 Dec 2026): the order with the
     customer's own reference and date, the route, one status, the amount and the one thing to do next. $rows are
     PortalOrderRow rows. --}}
<table>
    <thead><tr><th>Order</th><th>DO no.</th><th>Route</th><th>Status</th><th style="text-align:right">Amount</th><th>Action</th></tr></thead>
    <tbody>
    @forelse ($rows as $row)
        <tr @if ($row['old']) style="opacity:.6" @endif>
            <td>
                <span class="cell-main">{{ $row['number'] }}</span>
                <span class="cell-sub">{{ $row['date']?->format('d M Y') }}</span>
            </td>
            {{-- the customer's own DO number in a column of its own (client, 17 Dec 2026) --}}
            <td>{!! filled($row['reference']) ? e($row['reference']) : '<span class="muted">—</span>' !!}</td>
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
            <td><a class="row-action" href="{{ $row['action']['url'] }}" @if ($row['action']['new_tab']) target="_blank" rel="noopener" @endif>{{ $row['action']['label'] }}</a></td>
        </tr>
    @empty
        <tr><td colspan="6" class="muted">{{ $empty ?? 'No orders yet. Click "+ New order" to send your first one.' }}</td></tr>
    @endforelse
    </tbody>
</table>
