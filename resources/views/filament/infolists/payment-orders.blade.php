{{-- the orders of one payment (user, 10 Dec 2026): what was paid for each order, with its documents --}}
@php
    $rows = \App\Filament\Resources\PaymentSubmissionResource::orderRows($getRecord());
@endphp
<div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:.85rem">
        <thead>
            <tr style="text-align:left;border-bottom:1px solid #e5e7eb;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;color:#64748b">
                <th style="padding:.4rem .5rem">Order</th>
                <th style="padding:.4rem .5rem">CSN</th>
                <th style="padding:.4rem .5rem">Documents</th>
                <th style="padding:.4rem .5rem">Status</th>
                <th style="padding:.4rem .5rem;text-align:right">Amount (RM)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr style="border-bottom:1px solid #f1f5f9;vertical-align:top">
                    <td style="padding:.45rem .5rem">
                        @if ($row['order_url'])<a href="{{ $row['order_url'] }}" style="color:#1d4ed8;font-weight:600">{{ $row['order'] }}</a>@else{{ $row['order'] }}@endif
                    </td>
                    <td style="padding:.45rem .5rem">
                        @forelse ($row['csns'] as $doc)
                            <div><a href="{{ $doc['url'] }}" target="_blank" rel="noopener" style="color:#1d4ed8">{{ $doc['number'] }}</a></div>
                        @empty
                            —
                        @endforelse
                    </td>
                    <td style="padding:.45rem .5rem">
                        @forelse ($row['documents'] as $doc)
                            <div>
                                <span style="color:#64748b">{{ $doc['label'] }}</span>
                                @if ($doc['url'])<a href="{{ $doc['url'] }}" target="_blank" rel="noopener" style="color:#1d4ed8">{{ $doc['number'] }}</a>@else{{ $doc['number'] }}@endif
                            </div>
                        @empty
                            —
                        @endforelse
                    </td>
                    <td style="padding:.45rem .5rem">{{ $row['status'] }}</td>
                    <td style="padding:.45rem .5rem;text-align:right">{{ number_format($row['amount'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" style="padding:.5rem;font-weight:600">Total of this payment · {{ count($rows) }} order{{ count($rows) === 1 ? '' : 's' }}</td>
                <td style="padding:.5rem;text-align:right;font-weight:700">{{ number_format(collect($rows)->sum('amount'), 2) }}</td>
            </tr>
        </tfoot>
    </table>
</div>
