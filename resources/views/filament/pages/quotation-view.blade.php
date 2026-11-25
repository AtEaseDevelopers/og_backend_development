{{-- An accepted quotation, to read (user, 26 Nov 2026): its details and products laid out plainly - not the form with
     its fields greyed out - with the PDF and the customer's special prices at the top right. --}}
@php
    $info = $this->viewInfo();
    $view = $this->quotationView();
@endphp
<x-filament-panels::page class="ow-page">
    <style>
        .qv-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; flex-wrap: wrap; margin-bottom: .75rem; }
        .qv-status { font-weight: 600; color: #15803d; }
        .qv-card { background: var(--ow-surface, #fff); border: 1px solid var(--ow-line, #e5e7eb); border-radius: .75rem; padding: 1rem 1.15rem; margin-bottom: .9rem; }
        .dark .qv-card { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .qv-title { font-weight: 600; font-size: .95rem; margin-bottom: .7rem; }
        .qv-dl { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .7rem 1.5rem; }
        @media (max-width: 900px) { .qv-dl { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 560px) { .qv-dl { grid-template-columns: minmax(0, 1fr); } }
        .qv-dt { font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: rgb(107 114 128); margin-bottom: .1rem; }
        .qv-dd { font-size: .875rem; white-space: pre-line; }
        .qv-product { border: 1px solid var(--ow-line, #e5e7eb); border-radius: .6rem; margin-bottom: .7rem; overflow: hidden; }
        .dark .qv-product { border-color: rgb(55 65 81); }
        .qv-product-head { display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap; padding: .55rem .8rem; background: rgb(248 250 252); border-bottom: 1px solid var(--ow-line, #e5e7eb); }
        .dark .qv-product-head { background: rgb(30 41 59 / .6); border-color: rgb(55 65 81); }
        .qv-product-name { font-weight: 600; font-size: .875rem; }
        .qv-product-type { font-size: .75rem; color: rgb(107 114 128); }
        .qv-product-body { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: .8rem 1.5rem; padding: .7rem .8rem; }
        @media (max-width: 760px) { .qv-product-body { grid-template-columns: minmax(0, 1fr); } }
        .qv-ranges { width: 100%; border-collapse: collapse; font-size: .82rem; }
        .qv-ranges td { padding: .25rem .4rem; border-bottom: 1px solid var(--ow-line, #e5e7eb); }
        .dark .qv-ranges td { border-color: rgb(55 65 81); }
        .qv-ranges td:last-child { text-align: right; font-weight: 600; white-space: nowrap; }
        .qv-muted { color: rgb(107 114 128); font-size: .8rem; }
        .qv-extra { width: 100%; border-collapse: collapse; font-size: .85rem; }
        .qv-extra th { text-align: left; font-size: .7rem; text-transform: uppercase; color: rgb(107 114 128); padding: .3rem .4rem; border-bottom: 1px solid var(--ow-line, #e5e7eb); }
        .qv-extra td { padding: .35rem .4rem; border-bottom: 1px solid var(--ow-line, #e5e7eb); }
        .qv-extra .num { text-align: right; white-space: nowrap; }
    </style>

    <div class="qv-head">
        <div>
            <h1 class="ow-title">Quotation {{ $view['number'] }}</h1>
            @if ($info)<div class="qv-muted" style="margin-top:.2rem"><span class="qv-status">{{ $info['status'] }}</span> · it can no longer be changed</div>@endif
        </div>
        @if ($info)
            <div class="ow-actions">
                @if ($info['customer_url'])
                    <a href="{{ $info['customer_url'] }}" class="ow-btn" title="The customer's page: these prices are its special prices">Customer's special prices</a>
                @endif
                <a href="{{ $info['pdf'] }}" target="_blank" rel="noopener" class="ow-btn ow-btn-primary" title="Open the quotation PDF in a new tab to print">PDF</a>
            </div>
        @endif
    </div>

    <div class="qv-card">
        <div class="qv-title">Quotation details</div>
        <div class="qv-dl">
            @foreach ($view['details'] as $label => $value)
                <div><div class="qv-dt">{{ $label }}</div><div class="qv-dd">{{ $value }}</div></div>
            @endforeach
        </div>
    </div>

    <div class="qv-card">
        <div class="qv-title">Products · {{ count($view['products']) }}</div>
        @forelse ($view['products'] as $n => $product)
            <div class="qv-product">
                <div class="qv-product-head">
                    <span class="qv-product-name">{{ $n + 1 }}. {{ $product['name'] }}</span>
                    <span class="qv-product-type">{{ $product['type'] }}</span>
                </div>
                <div class="qv-product-body">
                    <div class="qv-dl">
                        <div><div class="qv-dt">Pickup location</div><div class="qv-dd">{{ $product['pickup'] ?? '—' }}</div></div>
                        <div><div class="qv-dt">Drop-off location</div><div class="qv-dd">{{ $product['dropoff'] ?? '—' }}</div></div>
                        <div><div class="qv-dt">Drop-off type</div><div class="qv-dd">{{ $product['drop_off_type'] }}</div></div>
                        @if ($product['size'])
                            <div><div class="qv-dt">Size</div><div class="qv-dd">{{ $product['size'] }}</div></div>
                        @endif
                        @foreach ($product['charges'] as $label => $amount)
                            <div><div class="qv-dt">{{ $label }}</div><div class="qv-dd">{{ $amount }}</div></div>
                        @endforeach
                    </div>
                    <div>
                        <div class="qv-dt">Quantity → price per unit</div>
                        @if ($product['ranges'] !== [])
                            <table class="qv-ranges">
                                @foreach ($product['ranges'] as $line)
                                    @php [$qty, $price] = array_pad(explode(' → ', $line, 2), 2, ''); @endphp
                                    <tr><td>{{ $qty }}</td><td>{{ $price }}</td></tr>
                                @endforeach
                            </table>
                        @else
                            <div class="qv-muted">No price range</div>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="qv-muted">No products.</div>
        @endforelse
    </div>

    @if ($view['extra'] !== [])
        <div class="qv-card">
            <div class="qv-title">Additional charges</div>
            <table class="qv-extra">
                <thead><tr><th>Charge</th><th class="num">Pick-up minimum</th><th class="num">Extra charges</th><th class="num">Total</th></tr></thead>
                <tbody>
                    @foreach ($view['extra'] as $line)
                        <tr>
                            <td>{{ $line['label'] }} ADD(+) <span class="qv-muted">per service</span></td>
                            <td class="num">RM {{ number_format($line['minimum'], 2) }}</td>
                            <td class="num">RM {{ number_format($line['extra'], 2) }}</td>
                            <td class="num"><strong>RM {{ number_format($line['amount'], 2) }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="ow-actions" style="justify-content:flex-end">
        <button type="button" wire:click="mountAction('history')" class="ow-btn">History</button>
        <a href="{{ \App\Filament\Resources\QuoteResource::getUrl('index') }}" class="ow-btn">Back to quotations</a>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
