{{-- Customer → Special price: read only (from the special price list and accepted quotations).
     Laid out as the quotation PDF (client, 8 Dec 2026): ITEM and a column per location, each product a heading with a
     line per quantity range, the chartered lorries their own block, then the additional charges and the minimum
     charge notes. A search box narrows the products. --}}
@php
    $layout = $getState() ?: [];
    $tables = $layout['tables'] ?? ['columns' => [], 'groups' => [], 'lorry' => null];
    $minimums = $layout['minimums'] ?? [];
    $extraCharges = $layout['extraCharges'] ?? [];
    $cell = fn ($value) => filled($value) ? preg_replace('/\bRM\s*/', '', (string) $value) : '-';
    $empty = ($tables['groups'] ?? []) === [] && empty($tables['lorry']);
    $productNames = array_map(fn (array $group) => mb_strtolower($group['name']), $tables['groups'] ?? []);
    $lorryNames = array_map(fn (array $row) => mb_strtolower($row['label']), $tables['lorry']['rows'] ?? []);
@endphp
<style>
    .csp-wrap { border: 1px solid rgb(229 231 235); border-radius: .75rem; overflow: hidden; overflow-x: auto; margin-bottom: 1rem; }
    .csp-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .875rem; }
    .csp-table th, .csp-table td { padding: .45rem .9rem; border-bottom: 1px solid rgb(229 231 235); text-align: left; vertical-align: top; }
    .csp-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; color: rgb(100 116 139); background: rgb(248 250 252); font-weight: 600; white-space: nowrap; }
    .csp-table td.csp-num, .csp-table th.csp-num { text-align: right; white-space: pre-line; font-variant-numeric: tabular-nums; min-width: 7rem; }
    .csp-table td:first-child, .csp-table th:first-child { min-width: 18rem; }
    .csp-table tbody:last-child tr:last-child td { border-bottom: 0; }
    .csp-product td { font-weight: 700; color: rgb(15 23 42); background: rgb(241 245 249); }
    .csp-qty td:first-child { padding-left: 1.75rem; color: rgb(71 85 105); }
    .csp-min td { color: rgb(146 64 14); font-size: .8rem; }
    .csp-price { font-weight: 600; color: rgb(4 120 87); }
    .csp-note { font-size: .8rem; color: rgb(100 116 139); margin-bottom: .75rem; }
    .csp-bar { display: flex; gap: .6rem; align-items: center; flex-wrap: wrap; margin-bottom: .75rem; }
    .csp-search { flex: 1; min-width: 14rem; max-width: 26rem; padding: .5rem .75rem; border: 1px solid rgb(209 213 219); border-radius: .5rem; font-size: .875rem; background: #fff; color: inherit; }
    .csp-count { font-size: .8rem; color: rgb(100 116 139); }
    .csp-lines { font-size: .82rem; color: rgb(51 65 85); }
    .csp-lines div { margin-bottom: .15rem; }
    .csp-lines-title { font-weight: 700; font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: rgb(100 116 139); margin: .25rem 0 .35rem; }
    .dark .csp-wrap, .dark .csp-table th, .dark .csp-table td, .dark .csp-search { border-color: rgb(55 65 81); }
    .dark .csp-table th { background: rgb(17 24 39); color: rgb(148 163 184); }
    .dark .csp-product td { background: rgb(31 41 55); color: rgb(241 245 249); }
    .dark .csp-qty td:first-child, .dark .csp-lines { color: rgb(203 213 225); }
    .dark .csp-min td { color: rgb(252 211 77); }
    .dark .csp-price { color: rgb(110 231 183); }
    .dark .csp-note, .dark .csp-count, .dark .csp-lines-title { color: rgb(148 163 184); }
    .dark .csp-search { background: rgb(17 24 39); }
</style>

<p class="csp-note">Used instead of the default price when this customer is selected. Special prices come from the special price list and from accepted quotations only; they cannot be added or changed here.</p>

@if ($empty)
    <p class="text-sm text-gray-500 dark:text-gray-400">No special price for this customer. The default price applies.</p>
@else
    {{-- the search hides the products (and lorries) whose name does not hold every word typed --}}
    <div x-data="{
            q: '',
            products: @js($productNames),
            lorries: @js($lorryNames),
            hit(name) { const words = this.q.toLowerCase().trim().split(/\s+/).filter(Boolean); return words.every(w => name.includes(w)); },
            hits(names) { return names.filter(name => this.hit(name)).length; },
        }">
        <div class="csp-bar">
            <input type="search" class="csp-search" placeholder="Search product or lorry" x-model="q" autocomplete="off">
            <span class="csp-count"><span x-text="hits(products) + hits(lorries)"></span> shown</span>
        </div>

        @if (($tables['groups'] ?? []) !== [])
            <div class="csp-wrap" x-show="hits(products) > 0">
                <table class="csp-table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            @foreach ($tables['columns'] as $column)
                                <th class="csp-num">{{ $column }} (RM)</th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($tables['groups'] as $group)
                        @php $singleLine = ($group['rows'][0]['label'] ?? null) === ''; @endphp
                        <tbody x-show="hit(@js(mb_strtolower($group['name'])))">
                            <tr class="csp-product">
                                <td @unless ($singleLine) colspan="{{ count($tables['columns']) + 1 }}" @endunless>{{ $group['name'] }}</td>
                                @if ($singleLine)
                                    @foreach ($tables['columns'] as $column)
                                        <td class="csp-num csp-price">{{ $cell($group['rows'][0]['prices'][$column] ?? null) }}</td>
                                    @endforeach
                                @endif
                            </tr>
                            @foreach (array_slice($group['rows'], $singleLine ? 1 : 0) as $row)
                                <tr @class(['csp-qty', 'csp-min' => $row['minimum'] ?? false])>
                                    <td>{{ $row['label'] }}</td>
                                    @foreach ($tables['columns'] as $column)
                                        <td @class(['csp-num', 'csp-price' => ! ($row['minimum'] ?? false)])>{{ $cell($row['prices'][$column] ?? null) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
        @endif

        @if (! empty($tables['lorry']))
            <div class="csp-wrap" x-show="hits(lorries) > 0">
                <table class="csp-table">
                    <thead>
                        <tr>
                            <th>Chartered lorry</th>
                            @foreach ($tables['lorry']['columns'] as $column)
                                <th class="csp-num">{{ $column }} (RM)</th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($tables['lorry']['rows'] as $row)
                        <tbody x-show="hit(@js(mb_strtolower($row['label'])))">
                            <tr>
                                <td style="font-weight:600">{{ $row['label'] }}</td>
                                @foreach ($tables['lorry']['columns'] as $column)
                                    <td class="csp-num csp-price">{{ $cell($row['prices'][$column] ?? null) }}</td>
                                @endforeach
                            </tr>
                        </tbody>
                    @endforeach
                </table>
            </div>
        @endif

        <p class="csp-note" x-show="hits(products) + hits(lorries) === 0" x-cloak>No product matches the search.</p>
    </div>

    @if ($extraCharges !== [])
        <div class="csp-lines">
            <div class="csp-lines-title">Additional charges</div>
            @foreach ($extraCharges as $line)
                <div>{{ $line }}</div>
            @endforeach
        </div>
    @endif

    @if ($minimums !== [])
        <div class="csp-lines" style="margin-top:.6rem">
            @foreach ($minimums as $line)
                <div>* {{ $line }}</div>
            @endforeach
        </div>
    @endif
@endif
