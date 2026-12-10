{{-- the body of a Goods Return Slip on the invoice's layout (user, 10 Dec 2026): the goods given back, no amounts, the
     reason and the three signatures --}}
<table class="items inv-items">
    <thead>
        <tr>
            <th class="inv-col-no">No.</th>
            <th>Item</th>
            <th class="inv-col-amt">Qty returned</th>
            <th class="inv-col-amt">Qty on the CSN</th>
        </tr>
    </thead>
    <tbody>
        @forelse($lines as $line)
            <tr>
                <td class="inv-col-no">{{ $loop->iteration }}</td>
                <td>{{ $line['item'] ?: '—' }}</td>
                <td class="inv-col-amt">{{ $line['returned'] ?? '' }}</td>
                <td class="inv-col-amt">{{ $line['of'] ?? '' }}</td>
            </tr>
        @empty
            <tr><td colspan="4" style="padding: 10px 5px; text-align: center; color: #666;">No items.</td></tr>
        @endforelse
    </tbody>
</table>
<div style="margin: 0 0 6px"><strong>Reason :</strong> {{ $slip['reason'] ?? '—' }}</div>
@if (filled($slip['remarks'] ?? null))
    <div style="margin: 0 0 6px"><strong>Remarks :</strong> {!! nl2br(e($slip['remarks'])) !!}</div>
@endif
<div style="margin: 10px 0 0">The goods listed above were returned to the customer in good order.</div>
<table style="width: 100%; margin-top: 70px; border-collapse: collapse;">
    <tr>
        <td style="width: 33%; padding: 0 12px; vertical-align: bottom;"><div style="border-top: 1px solid #111; padding-top: 4px; text-align: center;">Issued by<br><span style="color: #666">{{ $slip['issued_by'] ?? ' ' }}</span></div></td>
        <td style="width: 33%; padding: 0 12px; vertical-align: bottom;"><div style="border-top: 1px solid #111; padding-top: 4px; text-align: center;">Collected by<br><span style="color: #666">{{ filled($slip['collected_by'] ?? null) ? $slip['collected_by'] : 'Name / IC / Date' }}</span></div></td>
        <td style="width: 33%; padding: 0 12px; vertical-align: bottom;"><div style="border-top: 1px solid #111; padding-top: 4px; text-align: center;">Customer's chop &amp; signature<br><span style="color: #666">Date</span></div></td>
    </tr>
</table>
