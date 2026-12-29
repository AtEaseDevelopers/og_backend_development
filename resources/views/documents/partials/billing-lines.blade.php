{{-- the table of every billing document — Proforma Invoice, Cash Bill, Invoice, COD Invoice (client, 16 Nov 2026):
     No., Date, CSN, D/O, Consignee, Item, Amount; one row for one consignment note, its D/O numbers and its goods on
     one line. No From / To columns: their room goes to the consignee, whose full address prints under its name
     (client, 26 Dec 2026) --}}
<table class="items inv-items">
    <thead>
        <tr>
            <th class="inv-col-no">No.</th>
            <th class="inv-col-date">Date</th>
            <th class="inv-col-csn">CSN</th>
            <th class="inv-col-ref">D/O</th>
            <th class="inv-col-consignee">Consignee</th>
            <th class="inv-col-goods">Item</th>
            <th class="inv-col-amt">Amount (RM)</th>
        </tr>
    </thead>
    <tbody>
        @forelse($lines as $line)
            <tr>
                <td class="inv-col-no">{{ $loop->iteration }}</td>
                <td class="inv-col-date">{{ $line['date'] ?? '—' }}</td>
                <td class="inv-col-csn">{{ $line['csn_number'] ?? '—' }}</td>
                <td class="inv-col-ref">{{ implode(', ', $line['your_ref'] ?? []) ?: '—' }}</td>
                <td class="inv-col-consignee">
                    @forelse (($line['consignees'] ?? []) as $one)
                        <div class="inv-consignee">{{ $one['name'] }}@if (filled($one['collect_at'] ?? null))<br><strong>{{ $one['collect_at'] }}</strong>@endif @foreach ($one['address'] as $part)<br><span class="inv-consignee-address">{{ $part }}</span>@endforeach</div>
                    @empty
                        {{ $line['consignee'] ?? '—' }}
                    @endforelse
                </td>
                <td class="inv-col-goods">{{ implode(', ', $line['items'] ?? []) ?: '—' }}</td>
                <td class="inv-col-amt">{{ $line['amount'] ?? '' }}</td>
            </tr>
            {{-- extra charges of the CSN (forklift, manpower; client, 21 Dec 2026): apart from the transportation charge --}}
            @foreach (($line['extras'] ?? []) as $extra)
                <tr>
                    <td class="inv-col-no"></td>
                    <td colspan="5">Additional charge: {{ $extra['name'] }}</td>
                    <td class="inv-col-amt">{{ $extra['amount'] }}</td>
                </tr>
            @endforeach
            @if ($loop->last && ! empty($cancellationFee))
                <tr class="no-strike">
                    <td class="inv-col-no">{{ $loop->iteration + 1 }}</td>
                    <td colspan="5"><strong>Cancellation fee</strong></td>
                    <td class="inv-col-amt">{{ number_format((float) $cancellationFee, 2) }}</td>
                </tr>
            @endif
        @empty
            <tr>
                <td colspan="7" style="padding: 10px 5px; text-align: center; color: #666;">No lines.</td>
            </tr>
        @endforelse
    </tbody>
</table>
