{{-- a voided order's document (client, 15 Dec 2026): the word above the barcode, black outline only, and a line through
     each item (App\Support\OrderCancellation). A row with class no-strike (the cancellation fee) is not struck. --}}
@if (! empty($cancellation))
<style>
    .inv-items tbody td, .csn-doc-items tbody td, table.items tbody td { text-decoration: line-through; }
    .inv-items tbody tr.no-strike td { text-decoration: none; }
</style>
<div class="lh-copy" style="letter-spacing:.14em">CANCELLED</div><br>
@endif
