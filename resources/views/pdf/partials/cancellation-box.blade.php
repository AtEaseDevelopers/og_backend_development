{{-- a voided order's document: why, when and by whom, under the title (App\Support\OrderCancellation) --}}
@if (! empty($cancellation))
<table style="width:100%;border-collapse:collapse;margin:4px 0 10px;border:1px solid #000;page-break-inside:avoid"><tbody>
    <tr><td colspan="4" style="padding:3px 6px;border-bottom:1px solid #000;font-weight:bold;letter-spacing:1px">CANCELLATION</td></tr>
    <tr><td style="padding:3px 6px;width:5.6rem;font-weight:bold;vertical-align:top">Reason</td><td colspan="3" style="padding:3px 6px">{{ $cancellation['reason'] }}</td></tr>
    <tr><td style="padding:0 6px 4px;font-weight:bold">Cancelled on</td><td style="padding:0 6px 4px">{{ $cancellation['at'] }}</td><td style="padding:0 6px 4px;width:6rem;font-weight:bold">Cancelled by</td><td style="padding:0 6px 4px">{{ $cancellation['by'] }}</td></tr>
</tbody></table>
@endif
