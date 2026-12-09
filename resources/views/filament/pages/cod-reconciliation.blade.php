<x-filament-panels::page>
    {{-- what the page is for and how to use it (user, 10 Dec 2026: staff did not know) --}}
    <div style="border:1px solid #bfdbfe;background:#eff6ff;border-radius:.75rem;padding:.8rem 1rem;font-size:.85rem;line-height:1.5;color:#1e3a8a">
        <div style="font-weight:700;margin-bottom:.25rem">What this page is for</div>
        <div>It lists the money collected for COD orders: the cash a driver collected on delivery, and payments recorded on a COD order. Use it to check that the cash handed in matches what was collected.</div>
        <ol style="margin:.4rem 0 0 1.1rem;list-style:decimal">
            <li>Pick the <strong>payment date</strong> (today is shown first). Use Driver to see one driver's collections.</li>
            <li>Count the cash the driver hands in.</li>
            <li>Press <strong>Verify</strong> on the line and key in the amount received. If it is less than what the driver recorded, the shortage stays outstanding on the order.</li>
            <li>When every COD payment of the order is verified and the order is fully paid, its <strong>COD invoice</strong> is issued.</li>
        </ol>
        <div style="margin-top:.35rem">Tick several lines and use <strong>Verify selected</strong> when the amounts are exactly as the drivers recorded.</div>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
