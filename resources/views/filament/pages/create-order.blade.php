@php
    // several orders on one page, every one open (each in its colour); the page logic works on one order at a
    // time ($this->useOrder): the values of each order are read inside its own block below
    $pageOrders = $this->pageOrders();
    $multiOrder = count($pageOrders) > 1;
    $workingOrder = $this->activeOrder;
    $editing = $this->isEditing();
    // Create quotation reuses this page: customer or lead, no payment / photos
    $isQuote = $this->isQuote();
    $copy = $this->pageCopy();
    // an accepted quotation: read only, with its PDF at the top right (user, 26 Nov 2026)
    $viewOnly = $this->isViewOnly();
    $viewInfo = $viewOnly ? $this->viewInfo() : null;
    $headerEditable = $this->headerEditable();
    $pairs = $this->orders[$workingOrder]['pairs'] ?? [];
    $lockedCount = count(array_filter(array_keys($pairs), fn ($i) => $this->isPairLocked($i)));
    $locations = $this->locationOptions();
    $fromLocations = $this->fromLocationOptions();
    $stores = $this->storeOptions();
    $serviceOptions = $this->serviceTypeOptions();
    $newAddress = \App\Support\OrderFormOptions::NEW_ADDRESS;
@endphp

<x-filament-panels::page @class(['ow-page', 'ow-view-only' => $viewOnly])>
    {{-- consignor block: Pickup / Store switch, quick links beside a label, PIC + contact pair, store address card --}}
    <style>
        .ow-page .ow-party-head { display: flex; align-items: center; justify-content: space-between; gap: .5rem .75rem; flex-wrap: wrap; margin-bottom: .6rem; }
        .ow-page .ow-party-head .ow-party-title { margin: 0; }
        /* the consignor card light blue, the consignee card light pink (user, 10 Nov 2026) */
        .ow-page .ow-party.ow-party-consignor { background: #eff6ff; border-color: #bfdbfe; }
        .ow-page .ow-party.ow-party-consignee { background: #fdf2f8; border-color: #fbcfe8; }
        .dark .ow-page .ow-party.ow-party-consignor { background: rgb(30 58 138 / .18); border-color: rgb(59 130 246 / .35); }
        .dark .ow-page .ow-party.ow-party-consignee { background: rgb(131 24 67 / .18); border-color: rgb(236 72 153 / .35); }
        .ow-page .ow-seg { display: inline-flex; border: 1px solid var(--ow-line); border-radius: .5rem; overflow: hidden; background: var(--ow-bg); }
        .ow-page .ow-seg label { position: relative; display: inline-flex; align-items: center; margin: 0; padding: .3rem .85rem; font-size: .78rem; line-height: 1.2; color: var(--ow-muted); cursor: pointer; border-right: 1px solid var(--ow-line); user-select: none; }
        .ow-page .ow-seg label:last-child { border-right: 0; }
        .ow-page .ow-seg input { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: inherit; }
        .ow-page .ow-seg label:has(input:checked) { background: var(--ow-primary); color: var(--ow-primary-text); font-weight: 600; }
        .ow-page .ow-seg label:has(input:focus-visible) { outline: 2px solid var(--ow-link); outline-offset: -2px; }
        .ow-page .ow-seg label:has(input:disabled) { cursor: not-allowed; opacity: .65; }
        .ow-page .ow-label-row { display: flex; align-items: baseline; justify-content: space-between; gap: .5rem; }
        .ow-page .ow-label-row label { margin-bottom: .25rem; }
        .ow-page .ow-quick { display: inline-flex; gap: .75rem; font-size: .72rem; white-space: nowrap; }
        .ow-page .ow-quick .ow-btn-link { font-size: inherit; padding: 0; }
        .ow-page .ow-party .ow-pic-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .6rem; margin-top: .6rem; }
        /* extra PIC rows (user, 10 Nov 2026): under the first, a remove button beside the number */
        .ow-page .ow-pic-extra { margin-top: .4rem; }
        .ow-page .ow-pic-extra-row { display: flex; align-items: center; gap: .35rem; margin-top: .4rem; }
        .ow-page .ow-pic-extra-row .ow-input { flex: 1; min-width: 0; }
        .ow-page .ow-pic-typed { position: relative; }
        .ow-page .ow-pic-typed .ow-input { padding-right: 2rem; }
        .ow-page .ow-pic-to-list { position: absolute; right: .35rem; top: 50%; transform: translateY(-50%); border: 0; background: none; cursor: pointer; color: rgb(100 116 139); font-size: .95rem; padding: .15rem .3rem; }
        .ow-page .ow-pic-to-list:hover { color: rgb(var(--primary-600)); }
        .ow-page .ow-party .ow-pic-grid .ow-field + .ow-field { margin-top: 0; }
        .ow-page .ow-party .ow-pic-grid + .ow-field { margin-top: .6rem; }
        .ow-page .ow-store-card { margin-top: .4rem; border: 1px dashed var(--ow-line); border-radius: .5rem; padding: .5rem .65rem; background: var(--ow-bg); font-size: .8rem; }
        .ow-page .ow-store-address { white-space: pre-line; overflow-wrap: anywhere; }
        .ow-page .ow-fgrid-do { grid-template-columns: repeat(2, minmax(0, 1fr)); margin-top: .85rem; }
        /* Multiple consignees: one numbered box per consignee (client, 17 Nov 2026) */
        .ow-page .ow-cblk { border: 2px solid #f9a8d4; border-radius: .6rem; margin-top: .7rem; overflow: hidden; }
        .ow-page .ow-cblk-head { display: flex; justify-content: space-between; align-items: center; background: rgba(244, 114, 182, .16); color: #9d174d; border-bottom: 1px solid #f9a8d4; font-weight: 700; font-size: .8rem; letter-spacing: .04em; text-transform: uppercase; padding: .4rem .65rem; }
        .ow-page .ow-cblk-head i { display: inline-block; width: 1.3rem; height: 1.3rem; line-height: 1.3rem; text-align: center; border-radius: 50%; background: #f472b6; color: #fff; font-style: normal; margin-right: .45rem; }
        .ow-page .ow-cblk-head span:last-child { display: inline-flex; align-items: center; gap: .4rem; font-weight: 600; letter-spacing: 0; text-transform: none; }
        .ow-page .ow-cblk-body { padding: .2rem .65rem .65rem; }
        .ow-page .ow-cblk-count { font-size: .75rem; font-weight: 700; color: #be185d; }
        .ow-page .ow-cblk-add { display: block; width: 100%; margin: .7rem 0 .6rem; border: 2px dashed #f9a8d4; border-radius: .6rem; background: transparent; color: #be185d; font-weight: 700; font-size: .8rem; padding: .45rem; cursor: pointer; }
        .dark .ow-page .ow-cblk-head, .dark .ow-page .ow-cblk-count, .dark .ow-page .ow-cblk-add { color: #f9a8d4; }
        .dark .ow-page .ow-cblk, .dark .ow-page .ow-cblk-add { border-color: rgba(244, 114, 182, .55); }
        .dark .ow-page .ow-cblk-head { border-bottom-color: rgba(244, 114, 182, .55); }
        @media (max-width: 480px) {
            .ow-page .ow-party .ow-pic-grid, .ow-page .ow-fgrid-do { grid-template-columns: minmax(0, 1fr); }
        }
        /* photos of a consignor & consignee block: thumbnails (saved / picked) above the picker */
        .ow-page .ow-photo-grid { display: flex; flex-wrap: wrap; gap: .5rem; margin-bottom: .5rem; }
        .ow-page .ow-photo { position: relative; display: block; width: 6.5rem; border: 1px solid var(--ow-line); border-radius: .5rem; overflow: hidden; background: var(--ow-bg); color: var(--ow-text); text-decoration: none; }
        .ow-page a.ow-photo:hover { border-color: var(--ow-link); }
        .ow-page .ow-photo img, .ow-page .ow-photo .ow-photo-file { display: flex; align-items: center; justify-content: center; width: 100%; height: 4.5rem; object-fit: cover; background: var(--ow-soft-2); }
        .ow-page .ow-photo .ow-photo-file { font-size: .72rem; font-weight: 700; letter-spacing: .04em; color: var(--ow-muted); }
        .ow-page .ow-photo-name { display: block; padding: .2rem .35rem; font-size: .68rem; line-height: 1.3; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ow-page .ow-photo-tag { position: absolute; top: .25rem; left: .25rem; padding: 0 .35rem; border-radius: 999px; font-size: .6rem; line-height: 1.4; font-weight: 600; background: var(--ow-progress-bg); color: var(--ow-progress-fg); border: 1px solid var(--ow-progress-bd); }
        .ow-page .ow-photo-remove { position: absolute; top: .25rem; right: .25rem; display: inline-flex; align-items: center; justify-content: center; width: 1.35rem; height: 1.35rem; border: 0; border-radius: 999px; background: rgb(15 23 42 / .72); color: #fff; font-size: .7rem; line-height: 1; cursor: pointer; }
        .ow-page .ow-photo-remove:hover, .ow-page .ow-photo-remove:focus-visible { background: #b91c1c; outline: none; }
        /* product row: previous records (history) icon next to the remove button */
        .ow-page .ow-row-actions { display: inline-flex; align-items: center; gap: .4rem; }
        .ow-page .ow-head-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: center; gap: .5rem; }
        .ow-page .ow-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 1.85rem; height: 1.85rem; padding: 0; border: 1px solid var(--ow-line); border-radius: .45rem; background: var(--ow-bg); color: var(--ow-muted); cursor: pointer; }
        .ow-page .ow-icon-btn:hover, .ow-page .ow-icon-btn:focus-visible { color: var(--ow-link); border-color: var(--ow-link); outline: none; }
        .ow-page .ow-icon-btn svg { width: 1rem; height: 1rem; }
        /* product row: photos (small tiles, click to view) and the price keyed in when there is no rate */
        .ow-page .ow-pay-split { margin-top: .75rem; padding: .75rem .9rem; border: 1px solid var(--ow-line); border-radius: .6rem; }
        .ow-page .ow-pay-split-sum { margin-top: .5rem; text-align: right; font-size: .85rem; font-weight: 600; }
        .ow-page .ow-pay-change { margin-top: .75rem; padding: .6rem .9rem; border-radius: .6rem; background: rgb(240 253 244); border: 1px solid rgb(187 247 208); color: rgb(22 101 52); }
        .dark .ow-page .ow-pay-change { background: rgb(34 197 94 / .12); border-color: rgb(34 197 94 / .35); color: rgb(134 239 172); }
        /* the type and the sub-category wide enough to read (user, 30 Nov 2026); the product takes the rest */
        .ow-page .ow-product-pick { display: grid; grid-template-columns: minmax(9rem, 11.5rem) minmax(0, 1fr); gap: .4rem; }
        /* a dropdown never grows past its column over the box beside it: its longest option was setting its width (user, 16 Dec 2026) */
        .ow-page .ow-product-pick > * { min-width: 0; }
        /* type, sub-category, product on one line: the product gets the room (user, 25 Oct 2026) */
        .ow-page .ow-product-pick:has(> :nth-child(3)) { grid-template-columns: minmax(9rem, 11.5rem) minmax(9.5rem, 13rem) minmax(12rem, 1fr); }
        /* the product column takes the room: Quantity, Photos and the prices only what they need (user, 30 Nov 2026) */
        .ow-page .ow-products th:first-child { width: 100%; }
        .ow-page .ow-products th.ow-col-qty { min-width: 6.5rem; }
        .ow-page .ow-products th.ow-col-photos { min-width: 4.5rem; }
        .ow-page .ow-products th.ow-col-price { min-width: 12rem; }
        .ow-page .ow-products th.ow-col-total { min-width: 8rem; }
        .ow-page .ow-products th:last-child { min-width: 4.5rem; }
        .ow-page .ow-dims { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .4rem; margin-top: .45rem; }
        .ow-page .ow-dim { display: grid; gap: .15rem; font-size: .7rem; color: var(--ow-muted); }
        .ow-page .ow-dim-range { display: flex; align-items: center; gap: .25rem; }
        .ow-page .ow-dim-range .ow-input { min-width: 0; flex: 1 1 0; padding-left: .4rem; padding-right: .4rem; }
        /* Create quotation: the special price block under a product row (new product fields, conditions, ranges) */
        .ow-page .ow-special-row td { background: rgb(248 250 252); padding-top: .5rem; padding-bottom: .65rem; }
        .dark .ow-page .ow-special-row td { background: rgb(17 24 39 / .45); }
        .ow-page .ow-special { display: grid; gap: .5rem; }
        /* Create quotation: each product in its own bordered box (user, 25 Nov 2026) */
        .ow-page .ow-q-product { outline: 1px solid rgb(148 163 184 / .7); outline-offset: -1px; }
        .ow-page .ow-q-product-head td { background: rgb(241 245 249); padding: .35rem .6rem; border-bottom: 1px solid rgb(148 163 184 / .45); }
        .dark .ow-page .ow-q-product-head td { background: rgb(30 41 59 / .8); }
        .ow-page .ow-q-product-bar { display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
        .ow-page .ow-q-product-title { font-weight: 600; font-size: .8rem; }
        .ow-page .ow-q-gap td { height: .75rem; padding: 0; border: 0; background: transparent; }
        .ow-page .ow-num { text-align: right; white-space: nowrap; }
        .ow-page .ow-special-title { font-size: .72rem; font-weight: 600; color: var(--ow-muted); }
        .ow-page .ow-special-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(10rem, 1fr)); gap: .4rem; }
        .ow-page .ow-ranges { width: auto; border-collapse: collapse; font-size: .7rem; color: var(--ow-muted); }
        .ow-page .ow-ranges th, .ow-page .ow-ranges td { padding: .15rem .35rem; text-align: left; font-weight: 500; }
        .ow-page .ow-ranges .ow-input { width: 7rem; }
        @media (max-width: 639px) {
            .ow-page .ow-product-pick, .ow-page .ow-product-pick:has(> :nth-child(3)) { grid-template-columns: minmax(0, 1fr); }
            .ow-page .ow-dims { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        .ow-page .ow-item-photos { display: flex; flex-wrap: wrap; align-items: center; gap: .3rem; }
        .ow-page .ow-item-photo { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 2.4rem; height: 2.4rem; border: 1px solid var(--ow-line); border-radius: .4rem; overflow: hidden; background: var(--ow-soft-2); color: var(--ow-muted); font-size: .58rem; font-weight: 700; text-decoration: none; cursor: zoom-in; }
        .ow-page .ow-item-photo:hover, .ow-page .ow-item-photo:focus-visible { border-color: var(--ow-link); outline: none; }
        .ow-page .ow-item-photo img { width: 100%; height: 100%; object-fit: cover; }
        .ow-page .ow-item-photo.ow-item-photo-new { border-color: var(--ow-progress-bd); }
        .ow-page .ow-item-photo .ow-item-photo-x { position: absolute; top: 1px; right: 1px; display: inline-flex; align-items: center; justify-content: center; width: .95rem; height: .95rem; padding: 0; border: 0; border-radius: 999px; background: rgb(15 23 42 / .75); color: #fff; font-size: .55rem; line-height: 1; cursor: pointer; }
        .ow-page .ow-item-photo .ow-item-photo-x:hover, .ow-page .ow-item-photo .ow-item-photo-x:focus-visible { background: #b91c1c; outline: none; }
        .ow-page .ow-item-photo-add { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 2.4rem; height: 2.4rem; border: 1px dashed var(--ow-line); border-radius: .4rem; color: var(--ow-muted); cursor: pointer; }
        .ow-page .ow-item-photo-add:hover, .ow-page .ow-item-photo-add:focus-within { color: var(--ow-link); border-color: var(--ow-link); }
        .ow-page .ow-item-photo-add input { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
        .ow-page .ow-item-photo-add svg { width: 1.05rem; height: 1.05rem; pointer-events: none; }
        .ow-page .ow-manual-price { display: inline-flex; align-items: center; gap: .35rem; }
        .ow-page .ow-manual-price span { font-size: .78rem; color: var(--ow-muted); }
        .ow-page .ow-manual-price .ow-input { width: 7.5rem; text-align: right; }
    </style>
    @if ($editing)
        <style>
            .ow-page .ow-input:disabled, .ow-page .ow-select:disabled, .ow-page .ow-textarea:disabled { background: var(--ow-soft); color: var(--ow-muted); cursor: not-allowed; }
        </style>
        @if ($this->needsHeartbeat())
            <div wire:poll.2s="heartbeat" class="hidden" aria-hidden="true"></div>
        @endif
    @endif

    {{-- no "Back to quotations / orders" link where the path above already leads there (user, 4 Nov 2026) --}}
    @if (filled($copy['back_label'] ?? null))
        <a href="{{ $copy['back_url'] }}" class="ow-back">{{ $copy['back_label'] }}</a>
    @endif
    <div class="ow-head">
        <div>
            {{-- the main label only (user, 28 Oct 2026): no crumb line or description --}}
            <h1 class="ow-title">{{ $copy['title'] }}</h1>
            @if ($viewInfo)
                <div class="ow-note" style="margin-top:.2rem"><span class="ow-view-status">{{ $viewInfo['status'] }}</span> · shown as it was accepted, it can no longer be changed</div>
            @endif
        </div>
        @if ($viewInfo)
            <div class="ow-actions">
                @if ($viewInfo['customer_url'])
                    <a href="{{ $viewInfo['customer_url'] }}" class="ow-btn" title="The customer's page: these prices are its special prices">Customer's special prices</a>
                @endif
                <a href="{{ $viewInfo['pdf'] }}" target="_blank" rel="noopener" class="ow-btn ow-btn-primary" title="Open the quotation PDF in a new tab to print">PDF</a>
            </div>
        @endif
    </div>
    @if ($viewOnly)
        <style>
            /* read only: the fields show their values but take no input; the buttons that change the quotation are gone */
            .ow-view-only .ow-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; }
            .ow-view-only .ow-btn-link, .ow-view-only .ow-q-product-bar .ow-actions, .ow-view-only .ow-req, .ow-view-only .ow-icon-btn { display: none !important; }
            .ow-view-only .ow-view-status { font-weight: 600; color: #15803d; }
        </style>
    @endif

    {{-- the consignor is picked from the customers, as the Customer field (searchable, user 26 Oct 2026) --}}
    @php $consignorNames = $this->consignorNames(); @endphp

    <div class="ow-stack">
        @if ($isQuote && filled($this->prefilledFrom ?? null))
            <div class="ow-callout ow-callout-info">
                <strong>Prefilled from {{ $this->prefilledFrom }}'s special prices</strong> · one product a price row, with its locations, minimum charges and quantity ranges. Change what is needed, then create the quotation.
            </div>
        @endif
        @if (! $isQuote && $this->fromDeliveryOrder)
            <div class="ow-callout ow-callout-info">
                <strong>Filled from the Delivery Order {{ $this->fromDeliveryOrder['file'] }}</strong> · check every field before saving.
                @if ($this->fromDeliveryOrder['missing'] !== [])
                    Not found on the DO, fill in: {{ implode(', ', $this->fromDeliveryOrder['missing']) }}.
                @endif
            </div>
        @endif
        @if ($this->duplicatedFrom)
            <div class="ow-callout ow-callout-info">
                <strong>Prefilled from {{ $this->duplicatedFrom }}</strong> · the customer, consignors &amp; consignees and products are copied; the prices are today's. Check the details, then create the order.
            </div>
        @endif
        @if ($editing)
            <div class="ow-callout ow-callout-info">
                @if ($this->enquiryOnly)
                    <strong>Editing {{ $this->orderNumber }} · not priced yet</strong><br>
                    Changes update the submitted order form. The order records (one per consignor &amp; consignee) are created when pricing starts.
                @else
                    <strong>Editing {{ $this->orderNumber }} · {{ count($pairs) }} {{ \Illuminate\Support\Str::plural('record', count($pairs)) }}</strong><br>
                    Changes apply to records that are still a draft or in negotiation. Prices already on a record are kept; a product new to a record takes the UOM price-list rate once a salesperson owns the order.
                    @if ($lockedCount > 0)
                        {{ $lockedCount }} {{ \Illuminate\Support\Str::plural('record', $lockedCount) }} {{ $lockedCount === 1 ? 'is' : 'are' }} locked and shown read-only.
                    @endif
                @endif
            </div>
        @endif

        {{-- every order of the page, open and editable, in its colour: section 1 + its consignors & consignees --}}
        @foreach ($pageOrders as $pageOrder)
        @php
            $oi = $pageOrder['index'];
            $this->useOrder($oi);
            $form = $this->orders[$oi]['form'];
            $pairs = $this->orders[$oi]['pairs'];
            // the errors under the fields belong to the order that was checked
            $ep = $this->errorOrder === null || $this->errorOrder === $oi ? '' : 'other-order.';
            // a price list (user, 29 Oct 2026): the type is chosen first; it needs no customer, so those fields are not shown
            $priceList = $isQuote && (($form['quote_type'] ?? 'customer') === \App\Domains\Quotation\Models\Quote::TYPE_PRICE_LIST);
            $showPrices = $this->showPrices();
            $totals = $this->pairTotals();
            $uomOptions = $this->catalogOptions('uom');
            // chartered lorries are picked from the same list (one trip each)
            $lorryOptions = $this->catalogOptions('lorry');
            // the fleet's active lorries, for "Assign lorry" on a block
            $assignLorries = ($editing || $isQuote) ? [] : \App\Filament\Resources\ConsignmentNoteResource::lorryOptions();
            $productOptions = $uomOptions + $lorryOptions;
            // the product row: type first, then that type's products (a Measurement product with its size and weight)
            $productKinds = $this->productKinds();
            $measurementOptions = $this->measurementOptions();
            $kindOptions = ['item' => $this->kindProductOptions('item'), 'lorry' => $this->kindProductOptions('lorry')];
            $subOptions = ['item' => $this->subCategoryOptions('item'), 'lorry' => $this->subCategoryOptions('lorry')];
            // saved consignors / consignees (Master Data → Consignor / Consignee): the customer's tagged ones first
            $savedConsignors = $isQuote ? ['tagged' => [], 'others' => []] : $this->savedParties('consignor');
            $savedConsignees = $isQuote ? ['tagged' => [], 'others' => []] : $this->savedParties('consignee');
            $addresses = $this->addressOptions();
            $customerName = $this->customerName();
        @endphp
        <div @class(['ow-order', 'ow-order-multi' => $multiOrder]) style="--ow-order-color: {{ $pageOrder['color'] }}; --ow-order-tint: {{ $pageOrder['tint'] }}" wire:key="ow-order-{{ $oi }}" id="ow-order-{{ $oi }}">
        @if ($multiOrder)
            <div class="ow-order-head">
                <span><span class="ow-order-dot" aria-hidden="true"></span> Order {{ $pageOrder['number'] }} of {{ count($pageOrders) }}@if ($customerName) <span class="ow-note">· {{ $customerName }}</span>@endif</span>
                <button type="button" wire:click="removeOrder({{ $oi }})" wire:confirm="Remove order {{ $pageOrder['number'] }} from this page?" class="ow-btn ow-btn-sm ow-btn-danger">Remove order</button>
            </div>
        @endif

        {{-- 1. Customer & ownership --}}
        <div class="ow-card ow-card-pad" id="ow-order-section1-{{ $oi }}" @if ($viewOnly) inert @endif>
            <div class="ow-card-title">1. Customer &amp; ownership</div>
            {{-- one grid, visual order = DOM (tab) order: Customer · Billing address (2 columns) · Received through, then PIC · Contact number and the rest; on 2-column widths Customer takes its own row so Billing address does not leave a gap beside it --}}
            @php $customerTags = $this->customerTypeTags(); @endphp
            <style>
                .ow-page .ow-fgrid-cust .ow-field-wide { grid-column: span 2 / span 2; min-width: 0; }
                .ow-page .ow-fgrid-cust .ow-field-wide .ow-textarea { resize: vertical; }
                @media (max-width: 900px) { .ow-page .ow-fgrid-cust .ow-field-lead { grid-column: 1 / -1; } }
            </style>
            <div class="ow-fgrid ow-fgrid-cust">
                @if ($isQuote)
                    {{-- the client's two quotation types (user, 29 Oct 2026): chosen first; a price list needs no customer --}}
                    <div class="ow-field">
                        <label for="ow-quote-type-{{ $oi }}">Quotation type <span class="ow-req">*</span></label>
                        <select id="ow-quote-type-{{ $oi }}" wire:model.live="orders.{{ $oi }}.form.quote_type" class="ow-select">
                            @foreach (\App\Domains\Quotation\Models\Quote::TYPES as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error($ep.'form.quote_type')<div class="ow-field-error">{{ $message }}</div>@enderror
                    </div>
                    <div class="ow-field">
                        <label for="ow-quote-date-{{ $oi }}">Quotation date <span class="ow-req">*</span></label>
                        <input id="ow-quote-date-{{ $oi }}" type="date" wire:model="orders.{{ $oi }}.form.quote_date" class="ow-input">
                        @error($ep.'form.quote_date')<div class="ow-field-error">{{ $message }}</div>@enderror
                    </div>
                @endif
                @if ($isQuote && ! $priceList)
                    {{-- a customer, or a lead (a new customer without a record: "+ New lead" adds one to Master Data → Leads) --}}
                    <div class="ow-field ow-field-lead">
                        <label class="ow-label-row">
                            <span>Customer / lead <span class="ow-req">*</span></span>
                            <button type="button" wire:click="mountAction('createLead')" class="ow-btn-link">+ New lead</button>
                        </label>
                        <select wire:model.live="orders.{{ $oi }}.form.party" class="ow-select">
                            <option value="">— Select customer or lead —</option>
                            @foreach ($this->partyOptions() as $key => $party)
                                @php $customerKey = str_starts_with($key, 'customer:') ? substr($key, 9) : null; @endphp
                                <option value="{{ $key }}" @if ($party['lead']) data-og-tag="Lead" data-og-tag-tone="lead" @elseif ($customerKey && isset($customerTags[$customerKey])) data-og-tag="{{ $customerTags[$customerKey]['label'] }}" data-og-tag-tone="{{ $customerTags[$customerKey]['tone'] }}" @endif>{{ $party['label'] }}</option>
                            @endforeach
                        </select>
                        @error($ep.'form.party')<div class="ow-field-error">{{ $message }}</div>@enderror
                    </div>
                @elseif (! $isQuote)
                    <div class="ow-field ow-field-lead">
                        <label class="ow-label-row">
                            <span>Customer <span class="ow-req">*</span></span>
                            @if ($headerEditable)
                                {{-- a customer without a record yet: "+ New customer" adds one and picks it --}}
                                <button type="button" wire:click="mountAction('createCustomer', { order: {{ $oi }} })" class="ow-btn-link">+ New customer</button>
                            @endif
                        </label>
                        <select wire:model.live="orders.{{ $oi }}.form.customer_id" class="ow-select" @disabled(! $headerEditable)>
                            <option value="">— Select customer —</option>
                            @foreach ($this->customerOptions() as $id => $label)
                                <option value="{{ $id }}" @if (isset($customerTags[$id])) data-og-tag="{{ $customerTags[$id]['label'] }}" data-og-tag-tone="{{ $customerTags[$id]['tone'] }}" @endif>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error($ep.'form.customer_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                    </div>
                @endif
                @unless ($priceList)
                <div class="ow-field ow-field-wide" wire:key="ow-billing-address">
                    <label for="ow-billing-address-{{ $oi }}">Billing address</label>
                    <textarea id="ow-billing-address-{{ $oi }}" wire:model="orders.{{ $oi }}.form.customer_address" rows="2" class="ow-textarea" placeholder="{{ filled($form['customer_id'] ?? null) ? 'Customer\'s billing address' : 'Select a customer to fill in the billing address' }}" @disabled(! $headerEditable)></textarea>
                    @include('filament.pages.partials.order-postcode-state', ['model' => "orders.{$oi}.form.", 'prefix' => 'customer_', 'off' => ! $headerEditable])
                    @error($ep.'form.customer_address')<div class="ow-field-error">{{ $message }}</div>@enderror
                </div>
                @if ($this->showReceivedThrough())
                    <div class="ow-field">
                        <label>Received through (optional)</label>
                        <select wire:model="orders.{{ $oi }}.form.received_through" class="ow-select" @disabled(! $headerEditable)>
                            @if ($this->receivedThroughClearable())
                                <option value="">— Not specified —</option>
                            @endif
                            @foreach ($this->receivedThroughOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error($ep.'form.received_through')<div class="ow-field-error">{{ $message }}</div>@enderror
                    </div>
                @endif
                {{-- the customer's PICs (user, 10 Nov 2026): picked from the customer's saved PICs (Master Data →
                     Customers → Contact), which fills the number, or typed; "+ Add PIC" adds another --}}
                @php $savedPics = $this->customerPicOptions((string) ($form['customer_id'] ?? '')); @endphp
                <div class="ow-field">
                    <div class="ow-label-row">
                        <label for="ow-customer-pic-{{ $oi }}">PIC name</label>
                        @if ($headerEditable)<button type="button" wire:click="inOrder({{ $oi }}, 'addPic', 'customer', 0)" class="ow-btn-link">+ Add PIC</button>@endif
                    </div>
                    @include('filament.pages.partials.customer-pic-name', [
                        'model' => 'orders.'.$oi.'.form.customer_pic_name',
                        'value' => (string) ($form['customer_pic_name'] ?? ''),
                        'typed' => (bool) ($form['customer_pic_typed'] ?? false),
                        'savedPics' => $savedPics,
                        'editable' => $headerEditable,
                        'inputId' => 'ow-customer-pic-'.$oi,
                        'placeholder' => "Customer's person in charge",
                        'listAction' => "inOrder({$oi}, 'usePicList', -1)",
                        'extraClass' => '',
                    ])
                    @error($ep.'form.customer_pic_name')<div class="ow-field-error">{{ $message }}</div>@enderror
                    @foreach ($form['customer_pics_extra'] ?? [] as $pi => $extraPic)
                        <div wire:key="ow-o{{ $oi }}-customer-pic-{{ $pi }}">
                            @include('filament.pages.partials.customer-pic-name', [
                                'model' => 'orders.'.$oi.'.form.customer_pics_extra.'.$pi.'.name',
                                'value' => (string) ($extraPic['name'] ?? ''),
                                'typed' => (bool) ($extraPic['typed'] ?? false),
                                'savedPics' => $savedPics,
                                'editable' => $headerEditable,
                                'inputId' => null,
                                'placeholder' => 'PIC name '.($pi + 2),
                                'listAction' => "inOrder({$oi}, 'usePicList', {$pi})",
                                'extraClass' => 'ow-pic-extra',
                            ])
                        </div>
                    @endforeach
                </div>
                <div class="ow-field">
                    <label for="ow-customer-phone-{{ $oi }}">Contact number</label>
                    <input id="ow-customer-phone-{{ $oi }}" type="tel" inputmode="tel" wire:model.live.debounce.400ms="orders.{{ $oi }}.form.customer_pic_phone" class="ow-input" autocomplete="off" @disabled(! $headerEditable)>
                    @error($ep.'form.customer_pic_phone')<div class="ow-field-error">{{ $message }}</div>@enderror
                    @foreach ($form['customer_pics_extra'] ?? [] as $pi => $extraPic)
                        <div class="ow-pic-extra-row" wire:key="ow-o{{ $oi }}-customer-phone-{{ $pi }}">
                            <input type="tel" inputmode="tel" wire:model.live.debounce.400ms="orders.{{ $oi }}.form.customer_pics_extra.{{ $pi }}.phone" class="ow-input" autocomplete="off" placeholder="Contact number {{ $pi + 2 }}" @disabled(! $headerEditable)>
                            @if ($headerEditable)<button type="button" wire:click="inOrder({{ $oi }}, 'removePic', 'customer', 0, {{ $pi }})" class="ow-icon-btn" title="Remove this PIC" aria-label="Remove this PIC">✕</button>@endif
                        </div>
                    @endforeach
                </div>
                @endunless
                @if ($isQuote)
                {{-- the quotation's contact person (client, 6 Nov 2026): named at the foot of the PDF with the phone from
                     their user record; the user creating it unless another is chosen --}}
                <div class="ow-field">
                    <label>Contact person</label>
                    <select wire:model.live="orders.{{ $oi }}.form.contact_person_id" class="ow-select" @disabled(! $headerEditable)>
                        <option value="">— Contact person —</option>
                        @foreach ($this->contactPersonOptions() as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error($ep.'form.contact_person_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                </div>
                @endif
                @unless ($isQuote)
                <div class="ow-field">
                    <label>Salesperson</label>
                    <select wire:model.live="orders.{{ $oi }}.form.salesperson_id" class="ow-select" @disabled(! $this->salespersonEditable())>
                        @if ($this->allowNoSalesperson())
                            <option value="">— No salesperson yet —</option>
                        @endif
                        @foreach ($this->salespersonOptions() as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error($ep.'form.salesperson_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                </div>
                {{-- an order for an earlier day (user, 19 Dec 2026): for who holds "orders.backdate"; on Edit order too,
                     until the order is completed --}}
                @if ($this->canSetOrderDate())
                <div class="ow-field">
                    <label for="ow-order-date-{{ $oi }}">Order date</label>
                    <input id="ow-order-date-{{ $oi }}" type="date" wire:model="orders.{{ $oi }}.form.order_date" max="{{ now()->toDateString() }}" class="ow-input">
                    @error($ep.'form.order_date')<div class="ow-field-error">{{ $message }}</div>@enderror
                </div>
                @endif
                @if ($this->needsBranchChoice())
                <div class="ow-field">
                    <label>Branch <span class="ow-req">*</span></label>
                    <select wire:model="orders.{{ $oi }}.form.sa_location_id" class="ow-select">
                        <option value="">— Choose —</option>
                        @foreach ($this->branchChoiceOptions() as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <div class="ow-note">The order's documents take this branch's prefix.</div>
                    @error($ep.'form.sa_location_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                </div>
                @endif
                @endunless
            </div>
            {{-- the long note under the salesperson was removed (user, 28 Oct 2026); only the locks are still said --}}
            @if ($editing && (! $headerEditable || ! $this->salespersonEditable()))
                <p class="ow-note" style="margin-top:.5rem">
                    @if (! $headerEditable)Customer, billing address, received through and payment term are locked because a record of this order is confirmed.@endif
                    @if (! $this->salespersonEditable()) The salesperson is fixed for this order.@endif
                </p>
            @endif
        </div>

        @if ($isQuote)
            @include('filament.pages.partials.quote-products')
        @else
        {{-- 2. Consignor & consignee blocks --}}
        @foreach ($pairs as $i => $pair)
            @php $locked = $this->isPairLocked($i); @endphp
            <div class="ow-card ow-card-pad ow-pair" wire:key="ow-o{{ $oi }}-pair-{{ $i }}">
                <div class="ow-pair-head">
                    <div class="ow-card-title" style="margin:0">{{ 2 + $i }}. Consignor &amp; consignee @if (count($pairs) > 1)<span class="ow-pill ow-pill-gray ow-pill-plain">Record {{ $i + 1 }} of {{ count($pairs) }}</span>@endif
                        @if ($editing)
                            @if (filled($pair['record_number'] ?? null))
                                <span class="ow-pill ow-pill-gray ow-pill-plain ow-mono">{{ $pair['record_number'] }}</span>
                            @elseif (! $this->enquiryOnly)
                                <span class="ow-pill ow-pill-progress">New record</span>
                            @endif
                            @if ($locked)
                                <span class="ow-pill ow-pill-action">{{ $pair['lock_label'] ?? 'Locked' }}</span>
                            @endif
                        @endif
                    </div>
                    <div class="ow-pair-actions">
                        {{-- this consignor & consignee's payment term (each record its own; starts as the customer's) --}}
                        @php
                            $termOptions = $this->pairOrderTypeOptions($i);
                            $term = (string) ($pair['order_type'] ?? '');
                            $termTone = match ($term) { 'cash' => 'cash', 'cod' => 'cod', 'term' => 'term', default => 'none' };
                        @endphp
                        @php $termFixed = count($termOptions) <= 1 && array_key_exists($term, $termOptions); @endphp
                        <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.order_type" class="ow-term-select ow-term-{{ $termTone }}" title="{{ $locked ? 'Payment term (locked record)' : ($termFixed ? 'This customer\'s type allows '.($termOptions[$term] ?? $term).' only' : 'Payment term of this consignor & consignee') }}" aria-label="Payment term of consignor &amp; consignee {{ $i + 1 }}" @disabled($locked || count($termOptions) <= 1 && array_key_exists($term, $termOptions))>
                            @foreach ($termOptions as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @if ($this->canRemovePair($i))
                            <button type="button" wire:click="inOrder({{ $oi }}, 'removePair', {{ $i }})" class="ow-btn ow-btn-sm ow-btn-danger">Remove</button>
                        @endif
                    </div>
                </div>
                @error($ep.'pairs.'.$i.'.order_type')<div class="ow-field-error" style="margin:-.5rem 0 .75rem;text-align:right">{{ $message }}</div>@enderror

                @if ($locked)
                    <div class="ow-callout ow-callout-warning" style="margin-bottom:.85rem">{{ $pair['lock_note'] ?? 'This record is locked. Confirmed records are changed with the Revise action on the order page.' }}</div>
                @endif

                @if ($editing)<fieldset @disabled($locked) style="border:0;padding:0;margin:0;min-width:0">@endif
                @php
                    $isStore = ($pair['service_type'] ?? '') === \App\Enums\ServiceType::Store->value;
                    $fieldId = 'ow-o'.$oi.'-p'.$i;
                @endphp
                <div class="ow-grid-2">
                    <div class="ow-party ow-party-consignor">
                        <div class="ow-party-head">
                            <div class="ow-party-title" id="{{ $fieldId }}-consignor-title">Consignor</div>
                            {{-- Pickup (collected from the consignor) or Store (brought to an O&G branch): radios, so arrow keys switch --}}
                            <div class="ow-seg" role="radiogroup" aria-labelledby="{{ $fieldId }}-consignor-title">
                                @foreach ($serviceOptions as $value => $label)
                                    <label>
                                        <input type="radio" name="{{ $fieldId }}-mode" value="{{ $value }}" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.service_type">
                                        <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        @include('filament.pages.partials.saved-party-select', ['role' => 'consignor', 'parties' => $savedConsignors, 'model' => "orders.{$oi}.pairs.{$i}.consignor_party_id", 'oi' => $oi, 'pi' => $i, 'current' => $pair['consignor_name'] ?? '', 'partyId' => $pair['consignor_party_id'] ?? ''])
                        @error($ep.'pairs.'.$i.'.consignor_name')<div class="ow-field-error">{{ $message }}</div>@enderror
                        {{-- Customer Drop Off: the store the customer brings the goods to (Master Data → Stores), back on the form (user,
                             10 Nov 2026); the consignor's own address, From, PIC and contact stay as they are (user, 3 Nov 2026) --}}
                        @if ($isStore)
                            @php $storeInfo = $this->storeInfo($pair['store_id'] ?? null); @endphp
                            <div class="ow-field" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-store">
                                <label for="{{ $fieldId }}-store">Store (drop-off point) @unless ($isQuote)<span class="ow-req">*</span>@endunless</label>
                                <select id="{{ $fieldId }}-store" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.store_id" class="ow-select" @disabled($locked)>
                                    <option value="">— Select store —</option>
                                    @foreach ($stores as $id => $store)
                                        <option value="{{ $id }}" @if ($store['sub'] !== '') data-og-sub="{{ $store['sub'] }}" @endif>{{ $store['label'] }}</option>
                                    @endforeach
                                </select>
                                @error($ep.'pairs.'.$i.'.store_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                                @if ($storeInfo)
                                    <div class="ow-store-card">
                                        @if ($storeInfo['address'] !== '')
                                            <div class="ow-store-address">{{ $storeInfo['address'] }}</div>
                                        @endif
                                        @if ($storeInfo['branch'] !== '' || $storeInfo['pic'] !== '' || $storeInfo['phone'] !== '')
                                            <div class="ow-note">{{ collect([$storeInfo['branch'] !== '' ? 'Branch '.$storeInfo['branch'] : null, $storeInfo['pic'] !== '' ? 'PIC '.$storeInfo['pic'] : null, $storeInfo['phone'] !== '' ? 'Tel '.$storeInfo['phone'] : null])->filter()->implode(' · ') }}</div>
                                        @endif
                                    </div>
                                @elseif ($stores === [])
                                    <div class="ow-note" style="margin-top:.25rem">No store yet · add one in Master Data → Stores.</div>
                                @endif
                            </div>
                        @endif
                        <div class="ow-field">
                            <label for="{{ $fieldId }}-from">From (price list location)</label>
                            <select id="{{ $fieldId }}-from" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.from_location_id" class="ow-select">
                                <option value="">— Select —</option>
                                @foreach ($fromLocations as $id => $label)
                                    <option value="{{ $id }}">{{ $label }}</option>
                                @endforeach
                                {{-- a saved order's From that is no longer on the list (an area now under Klang Valley) still shows --}}
                                @if (filled($pair['from_location_id'] ?? null) && ! isset($fromLocations[$pair['from_location_id']]) && isset($locations[$pair['from_location_id']]))
                                    <option value="{{ $pair['from_location_id'] }}">{{ $locations[$pair['from_location_id']] }}</option>
                                @endif
                            </select>
                        </div>
                        <div class="ow-pic-grid">
                            {{-- more than one PIC (user, 10 Nov 2026): "+ Add PIC" adds a row; free to type --}}
                            <div class="ow-field">
                                <div class="ow-label-row">
                                    <label for="{{ $fieldId }}-consignor-pic">PIC name</label>
                                    @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'addPic', 'consignor', {{ $i }})" class="ow-btn-link">+ Add PIC</button>@endunless
                                </div>
                                <input id="{{ $fieldId }}-consignor-pic" type="text" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignor_pic_name" class="ow-input" autocomplete="off">
                                @error($ep.'pairs.'.$i.'.consignor_pic_name')<div class="ow-field-error">{{ $message }}</div>@enderror
                                @foreach ($pair['consignor_pics_extra'] ?? [] as $pi => $extraPic)
                                    <input type="text" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-consignor-pic-{{ $pi }}" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignor_pics_extra.{{ $pi }}.name" class="ow-input ow-pic-extra" autocomplete="off" placeholder="PIC name {{ $pi + 2 }}" @disabled($locked)>
                                @endforeach
                            </div>
                            <div class="ow-field">
                                <label for="{{ $fieldId }}-consignor-phone">Contact number</label>
                                <input id="{{ $fieldId }}-consignor-phone" type="tel" inputmode="tel" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignor_pic_phone" class="ow-input" autocomplete="off">
                                @error($ep.'pairs.'.$i.'.consignor_pic_phone')<div class="ow-field-error">{{ $message }}</div>@enderror
                                @foreach ($pair['consignor_pics_extra'] ?? [] as $pi => $extraPic)
                                    <div class="ow-pic-extra-row" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-consignor-phone-{{ $pi }}">
                                        <input type="tel" inputmode="tel" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignor_pics_extra.{{ $pi }}.phone" class="ow-input" autocomplete="off" placeholder="Contact number {{ $pi + 2 }}" @disabled($locked)>
                                        @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'removePic', 'consignor', {{ $i }}, {{ $pi }})" class="ow-icon-btn" title="Remove this PIC" aria-label="Remove this PIC">✕</button>@endunless
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        {{-- the consignor's own address on a Pickup and a Customer Drop Off alike, with Multiple address (user, 3 Nov 2026) --}}
                            <div class="ow-field" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-pickup">
                            <div class="ow-label-row">
                                <label for="{{ $fieldId }}-pickup">Consignor Address</label>
                                @unless ($isQuote || $locked)
                                    {{-- several addresses on this side, each with its own DO number (user, 28 Oct 2026); only one side can
                                         have several, so ticking this box unticks Multiple consignees (user, 10 Nov 2026) --}}
                                    <label class="ow-check" style="display:inline-flex;align-items:center;gap:.3rem;font-weight:400"><input type="checkbox" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.multi_pickup" x-on:change="if ($event.target.checked) $wire.set('orders.{{ $oi }}.pairs.{{ $i }}.multi_dropoff', false)"> <span>Multiple address</span></label>
                                @endunless
                            </div>
                                {{-- a text box (user, 26 Oct 2026): filled from the consignor's address, still editable --}}
                                <textarea id="{{ $fieldId }}-pickup" wire:model.blur="orders.{{ $oi }}.pairs.{{ $i }}.pickup_location" rows="4" class="ow-textarea" style="resize:vertical" placeholder="Filled from the consignor · or type the address" @disabled($locked)></textarea>
                                @include('filament.pages.partials.order-postcode-state', ['model' => "orders.{$oi}.pairs.{$i}.", 'prefix' => 'pickup_', 'off' => $locked])
                                @error($ep.'pairs.'.$i.'.pickup_location')<div class="ow-field-error">{{ $message }}</div>@enderror
                            @if (! empty($pair['multi_pickup']))
                                {{-- the consignor's other pick-up addresses (no DO number, client 17 Nov 2026): a box each with its own
                                     PIC name and contact number, and "+ Add PIC" like the consignor's own (client, 18 Nov 2026) --}}
                                @foreach ($pair['pickup_stops'] ?? [] as $si => $stop)
                                    @php $sm = "orders.{$oi}.pairs.{$i}.pickup_stops.{$si}"; @endphp
                                    <div wire:key="ow-o{{ $oi }}-pair-{{ $i }}-pickup-stop-{{ $si }}" style="border:1px solid var(--ow-line);border-radius:.5rem;padding:.5rem .65rem .65rem;margin-top:.5rem">
                                        <div class="ow-label-row">
                                            <label style="font-weight:700">Pick-up address {{ $si + 2 }}</label>
                                            @if (! $locked && count($pair['pickup_stops']) > 1)<button type="button" wire:click="inOrder({{ $oi }}, 'removeStop', {{ $i }}, 'pickup', {{ $si }})" class="ow-icon-btn" title="Remove address" aria-label="Remove address">✕</button>@endif
                                        </div>
                                        <textarea wire:model="{{ $sm }}.location" rows="2" class="ow-textarea" style="resize:vertical" placeholder="Address" aria-label="Pick-up address {{ $si + 2 }}" @disabled($locked)></textarea>
                                        @include('filament.pages.partials.order-postcode-state', ['model' => $sm.'.', 'prefix' => '', 'off' => $locked])
                                        <div class="ow-pic-grid">
                                            <div class="ow-field">
                                                <div class="ow-label-row">
                                                    <label>PIC name</label>
                                                    @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'addStopPic', {{ $i }}, {{ $si }})" class="ow-btn-link">+ Add PIC</button>@endunless
                                                </div>
                                                <input type="text" wire:model="{{ $sm }}.pic_name" class="ow-input" autocomplete="off" aria-label="PIC name" @disabled($locked)>
                                                @foreach ($stop['pics_extra'] ?? [] as $pi => $extraPic)
                                                    <input type="text" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-pickup-stop-{{ $si }}-pic-{{ $pi }}" wire:model="{{ $sm }}.pics_extra.{{ $pi }}.name" class="ow-input ow-pic-extra" autocomplete="off" placeholder="PIC name {{ $pi + 2 }}" @disabled($locked)>
                                                @endforeach
                                            </div>
                                            <div class="ow-field">
                                                <label>Contact number</label>
                                                <input type="tel" inputmode="tel" wire:model="{{ $sm }}.pic_phone" class="ow-input" autocomplete="off" aria-label="Contact number" @disabled($locked)>
                                                @foreach ($stop['pics_extra'] ?? [] as $pi => $extraPic)
                                                    <div class="ow-pic-extra-row" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-pickup-stop-{{ $si }}-phone-{{ $pi }}">
                                                        <input type="tel" inputmode="tel" wire:model="{{ $sm }}.pics_extra.{{ $pi }}.phone" class="ow-input" autocomplete="off" placeholder="Contact number {{ $pi + 2 }}" @disabled($locked)>
                                                        @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'removeStopPic', {{ $i }}, {{ $si }}, {{ $pi }})" class="ow-icon-btn" title="Remove this PIC" aria-label="Remove this PIC">✕</button>@endunless
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                                @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'addStop', {{ $i }}, 'pickup')" class="ow-btn-link" style="margin-top:.4rem">+ Add address</button>@endunless
                            @endif
                            </div>
                    </div>

                    <div class="ow-party ow-party-consignee">
                        @php $consigneeStore = ($pair['consignee_mode'] ?? '') === 'store'; @endphp
                        <div class="ow-party-head">
                            <div class="ow-party-title" id="{{ $fieldId }}-consignee-title">Consignee</div>
                            {{-- Deliver (to the consignee) or Store (to one of the company's stores, the customer collects there), user 27 Oct 2026 --}}
                            <div class="ow-seg" role="radiogroup" aria-labelledby="{{ $fieldId }}-consignee-title">
                                @foreach (['deliver' => 'Deliver', 'store' => 'Self Collection'] as $value => $label)
                                    <label>
                                        <input type="radio" name="{{ $fieldId }}-consignee-mode" value="{{ $value }}" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.consignee_mode" @disabled($locked)>
                                        <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        {{-- Multiple consignees (client, 17 Nov 2026): the tick sits at the top of the card; ticked, every consignee is
                             a numbered box of its own and the record's own consignee is Consignee 1 --}}
                        @php $multiC = ! empty($pair['multi_dropoff']) && ! $consigneeStore; $consigneeCount = 1 + count($pair['dropoff_stops'] ?? []); @endphp
                        @unless ($isQuote || $locked || $consigneeStore)
                            <div class="ow-label-row">
                                <label class="ow-check" style="display:inline-flex;align-items:center;gap:.3rem;font-weight:400"><input type="checkbox" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.multi_dropoff" x-on:change="if ($event.target.checked) $wire.set('orders.{{ $oi }}.pairs.{{ $i }}.multi_pickup', false)"> <span>Multiple consignees</span></label>
                                @if ($multiC)<span class="ow-cblk-count">{{ $consigneeCount }} consignees on this record</span>@endif
                            </div>
                        @endunless
                        @if ($multiC)
                            <div class="ow-cblk" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-consignee-1">
                                <div class="ow-cblk-head"><span><i>1</i>Consignee 1</span><span>1 of {{ $consigneeCount }}</span></div>
                                <div class="ow-cblk-body">
                        @endif
                        {{-- the DO number is keyed in first, on the consignee (client, 17 Nov 2026): several numbers with a comma,
                             "-" when the customer has none; nothing about it on the consignor side --}}
                        <div class="ow-field">
                            <label for="{{ $fieldId }}-do">DO number @unless ($isQuote)<span class="ow-req">*</span>@endunless</label>
                            <input id="{{ $fieldId }}-do" type="text" wire:model.blur="orders.{{ $oi }}.pairs.{{ $i }}.customer_do_number" class="ow-input" maxlength="255" placeholder="Several: separate with a comma · none: type -">
                            @error($ep.'pairs.'.$i.'.customer_do_number')<div class="ow-field-error">{{ $message }}</div>@enderror
                            {{-- a DO number already on another order (client, 26 Nov 2026): a warning only, the order is still saved --}}
                            @if (($usedDo = $this->usedDoNumbers($i)) !== [])
                                <div class="ow-field-warning" style="color:#b45309;font-size:.72rem;margin-top:.2rem">
                                    ⚠ Used before: @foreach ($usedDo as $doNo => $onOrders){{ $doNo }} (order {{ implode(', ', array_slice($onOrders, 0, 3)) }}{{ count($onOrders) > 3 ? ' +'.(count($onOrders) - 3) : '' }})@if (! $loop->last); @endif @endforeach · you can still save.
                                </div>
                            @endif
                        </div>
                        @include('filament.pages.partials.saved-party-select', ['role' => 'consignee', 'parties' => $savedConsignees, 'model' => "orders.{$oi}.pairs.{$i}.consignee_party_id", 'oi' => $oi, 'pi' => $i, 'current' => $pair['consignee_name'] ?? '', 'partyId' => $pair['consignee_party_id'] ?? ''])
                        @error($ep.'pairs.'.$i.'.consignee_name')<div class="ow-field-error">{{ $message }}</div>@enderror
                        @if ($consigneeStore)
                            @php $collectInfo = $this->storeInfo($pair['consignee_store_id'] ?? null); @endphp
                            <div class="ow-field" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-consignee-store">
                                <label for="{{ $fieldId }}-consignee-store">(Drop Off) Store <span class="ow-req">*</span></label>
                                <select id="{{ $fieldId }}-consignee-store" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.consignee_store_id" class="ow-select" @disabled($locked)>
                                    <option value="">— Select store —</option>
                                    @foreach ($stores as $id => $store)
                                        <option value="{{ $id }}" @if ($store['sub'] !== '') data-og-sub="{{ $store['sub'] }}" @endif>{{ $store['label'] }}</option>
                                    @endforeach
                                </select>
                                @error($ep.'pairs.'.$i.'.consignee_store_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                                <div class="ow-note" style="margin-top:.3rem">The customer collects the goods at this store. A subsheet with transfer code <strong>O</strong> (own collection) is created with the CSN.</div>
                            </div>
                            {{-- Self Collection (user, 3 Nov 2026): the store's address is the consignee address, shown under the store --}}
                            @php $collectInfo = $collectInfo ?? $this->storeInfo($pair['consignee_store_id'] ?? null); @endphp
                            <div class="ow-field" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-collect-address">
                                <label>Store Address</label>
                                <div class="ow-store-card">
                                    @if ($collectInfo && $collectInfo['address'] !== '')
                                        <div class="ow-store-address">{{ $collectInfo['address'] }}</div>
                                        @if ($collectInfo['pic'] !== '' || $collectInfo['phone'] !== '')
                                            <div class="ow-note">{{ collect([$collectInfo['pic'] !== '' ? 'PIC '.$collectInfo['pic'] : null, $collectInfo['phone'] !== '' ? 'Tel '.$collectInfo['phone'] : null])->filter()->implode(' · ') }}</div>
                                        @endif
                                    @elseif ($collectInfo)
                                        <div class="ow-note">No address saved for {{ $collectInfo['name'] }} yet · add it in Master Data → Stores.</div>
                                    @else
                                        <div class="ow-note">Select the store above.</div>
                                    @endif
                                </div>
                            </div>
                        @endif
                        <div class="ow-field">
                            <label for="{{ $fieldId }}-to">To (price list location)</label>
                            <select id="{{ $fieldId }}-to" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.to_location_id" class="ow-select">
                                <option value="">— Select —</option>
                                @foreach ($locations as $id => $label)
                                    <option value="{{ $id }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="ow-pic-grid">
                            {{-- more than one PIC (user, 10 Nov 2026): "+ Add PIC" adds a row; free to type --}}
                            <div class="ow-field">
                                <div class="ow-label-row">
                                    <label for="{{ $fieldId }}-consignee-pic">PIC name</label>
                                    @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'addPic', 'consignee', {{ $i }})" class="ow-btn-link">+ Add PIC</button>@endunless
                                </div>
                                <input id="{{ $fieldId }}-consignee-pic" type="text" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignee_pic_name" class="ow-input" autocomplete="off">
                                @error($ep.'pairs.'.$i.'.consignee_pic_name')<div class="ow-field-error">{{ $message }}</div>@enderror
                                @foreach ($pair['consignee_pics_extra'] ?? [] as $pi => $extraPic)
                                    <input type="text" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-consignee-pic-{{ $pi }}" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignee_pics_extra.{{ $pi }}.name" class="ow-input ow-pic-extra" autocomplete="off" placeholder="PIC name {{ $pi + 2 }}" @disabled($locked)>
                                @endforeach
                            </div>
                            <div class="ow-field">
                                <label for="{{ $fieldId }}-consignee-phone">Contact number</label>
                                <input id="{{ $fieldId }}-consignee-phone" type="tel" inputmode="tel" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignee_pic_phone" class="ow-input" autocomplete="off">
                                @error($ep.'pairs.'.$i.'.consignee_pic_phone')<div class="ow-field-error">{{ $message }}</div>@enderror
                                @foreach ($pair['consignee_pics_extra'] ?? [] as $pi => $extraPic)
                                    <div class="ow-pic-extra-row" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-consignee-phone-{{ $pi }}">
                                        <input type="tel" inputmode="tel" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.consignee_pics_extra.{{ $pi }}.phone" class="ow-input" autocomplete="off" placeholder="Contact number {{ $pi + 2 }}" @disabled($locked)>
                                        @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'removePic', 'consignee', {{ $i }}, {{ $pi }})" class="ow-icon-btn" title="Remove this PIC" aria-label="Remove this PIC">✕</button>@endunless
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        @if (! $consigneeStore)
                        <div class="ow-field" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-dropoff">
                            <div class="ow-label-row">
                                <label for="{{ $fieldId }}-dropoff">Consignee Address</label>
                            </div>
                            {{-- a text box (user, 26 Oct 2026): filled from the consignee's address, still editable --}}
                            <textarea id="{{ $fieldId }}-dropoff" wire:model.blur="orders.{{ $oi }}.pairs.{{ $i }}.drop_off_location" rows="2" class="ow-textarea" style="resize:vertical" placeholder="Filled from the consignee · or type the address" @disabled($locked)></textarea>
                            @include('filament.pages.partials.order-postcode-state', ['model' => "orders.{$oi}.pairs.{$i}.", 'prefix' => 'drop_off_', 'off' => $locked])
                            @error($ep.'pairs.'.$i.'.drop_off_location')<div class="ow-field-error">{{ $message }}</div>@enderror
                        </div>
                        @if ($multiC)
                                </div>
                            </div>
                            {{-- Consignee 2, 3 … (client, 17 Nov 2026): each in its own numbered box with the same fields as the first and
                                 its own DO number (several with a comma, "-" when the customer has none) --}}
                            @foreach ($pair['dropoff_stops'] ?? [] as $si => $stop)
                                <div class="ow-cblk" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-dropoff-stop-{{ $si }}">
                                    <div class="ow-cblk-head">
                                        <span><i>{{ $si + 2 }}</i>Consignee {{ $si + 2 }}</span>
                                        <span>{{ $si + 2 }} of {{ $consigneeCount }}@if (! $locked && count($pair['dropoff_stops']) > 1)<button type="button" wire:click="inOrder({{ $oi }}, 'removeStop', {{ $i }}, 'dropoff', {{ $si }})" class="ow-icon-btn" title="Remove this consignee" aria-label="Remove this consignee">&#10005;</button>@endif</span>
                                    </div>
                                    <div class="ow-cblk-body">
                                        <div class="ow-field">
                                            <label>DO number <span class="ow-req">*</span></label>
                                            <input type="text" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.dropoff_stops.{{ $si }}.do_number" class="ow-input" maxlength="255" placeholder="Several: separate with a comma · none: type -" @disabled($locked)>
                                            @error($ep.'pairs.'.$i.'.dropoff_stops.'.$si.'.do_number')<div class="ow-field-error">{{ $message }}</div>@enderror
                                        </div>
                                        @php $dm = "orders.{$oi}.pairs.{$i}.dropoff_stops.{$si}"; @endphp
                                        <div class="ow-field">
                                            {{-- "+ New consignee", "To (price list location)" and "+ Add PIC" as on Consignee 1
                                                 (client, 18 Dec 2026: the further consignees missed them) --}}
                                            <div class="ow-label-row">
                                                <label>Consignee</label>
                                                @unless ($locked)<button type="button" wire:click="mountAction('createParty', { order: {{ (int) $oi }}, pair: {{ (int) $i }}, role: 'consignee', stop: {{ (int) $si }} })" class="ow-btn-link">+ New consignee</button>@endunless
                                            </div>
                                            {{-- the saved consignees, as on the first consignee (user, 9 Dec 2026): picking one fills the name,
                                                 PIC, contact number and address. One field, no name box under it, as on Consignee 1 (client,
                                                 19 Dec 2026, Question 4); a consignee not in the list is added with "+ New consignee" --}}
                                            <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.dropoff_stops.{{ $si }}.party_id" class="ow-select" aria-label="Consignee {{ $si + 2 }}" @disabled($locked)>
                                                {{-- a name kept on the order without a saved record (an order being edited): shown as the current choice --}}
                                                <option value="">{{ blank($stop['party_id'] ?? null) && trim((string) ($stop['name'] ?? '')) !== '' ? $stop['name'] : '— Select consignee —' }}</option>
                                                @if (($savedConsignees['tagged'] ?? []) !== [])
                                                    <optgroup label="{{ $customerName ?: 'This customer' }}">
                                                        @foreach ($savedConsignees['tagged'] as $id => $party)
                                                            <option value="{{ $id }}" @if ($party['tag'] !== '') data-og-tag="{{ $party['tag'] }}" @endif @if ($party['sub'] !== '') data-og-sub="{{ $party['sub'] }}" @endif>{{ $party['label'] }}</option>
                                                        @endforeach
                                                    </optgroup>
                                                @endif
                                                @if (($savedConsignees['others'] ?? []) !== [])
                                                    <optgroup label="{{ ($savedConsignees['tagged'] ?? []) !== [] ? 'Others' : 'Consignees' }}">
                                                        @foreach ($savedConsignees['others'] as $id => $party)
                                                            <option value="{{ $id }}" @if ($party['tag'] !== '') data-og-tag="{{ $party['tag'] }}" @endif @if ($party['sub'] !== '') data-og-sub="{{ $party['sub'] }}" @endif>{{ $party['label'] }}</option>
                                                        @endforeach
                                                    </optgroup>
                                                @endif
                                            </select>
                                        </div>
                                        <div class="ow-field">
                                            <label>To (price list location)</label>
                                            <select wire:model="{{ $dm }}.location_id" class="ow-select" aria-label="To (price list location) of consignee {{ $si + 2 }}" @disabled($locked)>
                                                <option value="">— Select —</option>
                                                @foreach ($locations as $id => $label)
                                                    <option value="{{ $id }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="ow-pic-grid">
                                            <div class="ow-field">
                                                <div class="ow-label-row">
                                                    <label>PIC name</label>
                                                    @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'addDropPic', {{ $i }}, {{ $si }})" class="ow-btn-link">+ Add PIC</button>@endunless
                                                </div>
                                                <input type="text" wire:model="{{ $dm }}.pic_name" class="ow-input" autocomplete="off" @disabled($locked)>
                                                @foreach ($stop['pics_extra'] ?? [] as $pi => $extraPic)
                                                    <input type="text" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-dropoff-stop-{{ $si }}-pic-{{ $pi }}" wire:model="{{ $dm }}.pics_extra.{{ $pi }}.name" class="ow-input ow-pic-extra" autocomplete="off" placeholder="PIC name {{ $pi + 2 }}" @disabled($locked)>
                                                @endforeach
                                            </div>
                                            <div class="ow-field">
                                                <label>Contact number</label>
                                                <input type="tel" inputmode="tel" wire:model="{{ $dm }}.pic_phone" class="ow-input" autocomplete="off" @disabled($locked)>
                                                @foreach ($stop['pics_extra'] ?? [] as $pi => $extraPic)
                                                    <div class="ow-pic-extra-row" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-dropoff-stop-{{ $si }}-phone-{{ $pi }}">
                                                        <input type="tel" inputmode="tel" wire:model="{{ $dm }}.pics_extra.{{ $pi }}.phone" class="ow-input" autocomplete="off" placeholder="Contact number {{ $pi + 2 }}" @disabled($locked)>
                                                        @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'removeDropPic', {{ $i }}, {{ $si }}, {{ $pi }})" class="ow-icon-btn" title="Remove this PIC" aria-label="Remove this PIC">✕</button>@endunless
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                        <div class="ow-field">
                                            <label>Consignee Address</label>
                                            <textarea wire:model="orders.{{ $oi }}.pairs.{{ $i }}.dropoff_stops.{{ $si }}.location" rows="2" class="ow-textarea" style="resize:vertical" placeholder="Address" @disabled($locked)></textarea>
                                            @include('filament.pages.partials.order-postcode-state', ['model' => "orders.{$oi}.pairs.{$i}.dropoff_stops.{$si}.", 'prefix' => '', 'off' => $locked])
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                            @unless ($locked)<button type="button" wire:click="inOrder({{ $oi }}, 'addStop', {{ $i }}, 'dropoff')" class="ow-cblk-add">+ Add consignee</button>@endunless
                        @endif
                        @endif
                        <div class="ow-field">
                            <label for="{{ $fieldId }}-dropoff-type">Drop-off type</label>
                            <select id="{{ $fieldId }}-dropoff-type" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.drop_off_type" class="ow-select">
                                @foreach ($this->dropOffTypeOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>

                {{-- the DO number moved onto the Consignee card (client, 17 Nov 2026) --}}
                <div class="ow-fgrid ow-fgrid-do">
                    {{-- the day the goods are picked up (client, 18 Nov 2026): CSN management lists the CSN on that day;
                         changed later on the order page --}}
                    {{-- not on a Customer Drop Off: there is no pickup (user, 19 Nov 2026) --}}
                    @unless ($editing || $isQuote || $isStore)
                        <div class="ow-field">
                            <label for="{{ $fieldId }}-pickup-date">Pickup date</label>
                            <input id="{{ $fieldId }}-pickup-date" type="date" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.pickup_date" class="ow-input" min="{{ today()->toDateString() }}">
                            @error($ep.'pairs.'.$i.'.pickup_date')<div class="ow-field-error">The pickup date cannot be earlier than today.</div>@enderror
                        </div>
                    @endunless
                    <div class="ow-field">
                        <label for="{{ $fieldId }}-delivery">Expected delivery date</label>
                        <input id="{{ $fieldId }}-delivery" type="text" wire:model="orders.{{ $oi }}.pairs.{{ $i }}.expected_delivery_date" class="ow-input" maxlength="255" autocomplete="off" placeholder="Optional · e.g. 13/10 before noon">
                        @error($ep.'pairs.'.$i.'.expected_delivery_date')<div class="ow-field-error">{{ $message }}</div>@enderror
                    </div>
                </div>

                {{-- a chartered lorry, or several consignees (client, 16 Dec 2026): the lorry and the transfer code are set
                     here, a row per CSN the record will make, both optional; such a record is not asked in the window --}}
                @php $csnRows = ($editing || $isQuote) ? [] : $this->csnRows($pair); @endphp
                @if ($csnRows !== [])
                    @php $csnCodes = \App\Filament\Resources\ConsignmentNoteResource::transferCodeOptions(); @endphp
                    <div style="margin-top:.85rem" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-csn-assign">
                        <div class="ow-label-row"><label style="font-weight:700">Lorry and transfer code</label><span class="ow-note">Optional · can be set on the CSN later</span></div>
                        @foreach ($csnRows as $cn => $csnLabel)
                            @php $cm = "orders.{$oi}.pairs.{$i}.csn_assign.{$cn}"; @endphp
                            <div class="ow-fgrid ow-fgrid-2" style="margin-top:.4rem" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-csn-assign-{{ $cn }}">
                                <div class="ow-field">
                                    <label for="{{ $fieldId }}-csn-lorry-{{ $cn }}">{{ $csnLabel }} · Lorry</label>
                                    <select id="{{ $fieldId }}-csn-lorry-{{ $cn }}" wire:model="{{ $cm }}.lorry_id" class="ow-select">
                                        <option value="">— Assign later —</option>
                                        @foreach ($assignLorries as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    @error($ep.'pairs.'.$i.'.csn_assign.'.$cn.'.lorry_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                                </div>
                                <div class="ow-field">
                                    <label for="{{ $fieldId }}-csn-code-{{ $cn }}">Transfer code</label>
                                    <select id="{{ $fieldId }}-csn-code-{{ $cn }}" wire:model="{{ $cm }}.transfer_code" class="ow-select">
                                        <option value="">— None —</option>
                                        @foreach ($csnCodes as $code => $label)
                                            <option value="{{ $code }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif

                <div class="ow-table-wrap" style="margin-top:.9rem">
                    <table class="ow-price-table ow-products">
                        <thead>
                            <tr>
                                <th>Product <span class="ow-req">*</span></th>
                                <th class="ow-col-qty">Quantity <span class="ow-req">*</span></th>
                                @unless ($isQuote)<th class="ow-col-photos">Photos</th>@endunless
                                <th class="ow-num ow-col-price">Unit price</th>
                                <th class="ow-num ow-col-total">Line total</th>
                                <th style="width:4.5rem">
                                    @if (! $locked && filled($form['customer_id'] ?? null))
                                        {{-- every product's earlier orders of this customer; a row's own icon shows that product only --}}
                                        <button type="button" wire:click="mountAction('customerHistory', { order: {{ $oi }} })" class="ow-icon-btn" title="All previous records of this customer" aria-label="All previous records of this customer">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/><path d="M12 7v5l3 2"/></svg>
                                        </button>
                                    @endif
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pair['items'] as $j => $item)
                                @php $fixedItem = blank($item['kind'] ?? null) && (($item['line_type'] ?? 'uom') === 'item' || (filled($item['item_name'] ?? null) && ! array_key_exists((string) ($item['catalog_key'] ?? ''), $productOptions))); @endphp
                                <tr wire:key="ow-o{{ $oi }}-pair-{{ $i }}-item-{{ $j }}">
                                    <td style="min-width:30rem">
                                        @if ($fixedItem)
                                            {{-- product kept from the order record that is not in the UOM product list --}}
                                            <input type="text" class="ow-input" value="{{ $item['item_name'] }}" readonly>
                                            <div class="ow-price-hint">{{ ($item['line_type'] ?? '') === 'lorry' ? 'Lorry type' : (($item['line_type'] ?? '') === 'item' && filled($item['catalog_key'] ?? null) ? 'Transport item' : 'Not in the product list · remove it and pick a product to change it') }}</div>
                                        @else
                                            @php $kind = $this->itemKind($item); @endphp
                                            <div class="ow-product-pick">
                                                <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.kind" class="ow-select" aria-label="Product type">
                                                    <option value="">— Type —</option>
                                                    @foreach ($productKinds as $value => $label)
                                                        <option value="{{ $value }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                                @if ($kind === 'measurement')
                                                    <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.sub_category" class="ow-select" aria-label="Sub-category">
                                                        <option value="">— Sub-category —</option>
                                                        @foreach ($measurementOptions as $value => $label)
                                                            <option value="{{ $value }}">{{ $label }}</option>
                                                        @endforeach
                                                        <option value="{{ \App\Filament\Pages\CreateOrder::OTHER_PRODUCT }}">Others</option>
                                                    </select>
                                                    {{-- the sizes the product has in Master Data → Measurements (user, 25 Nov 2026): choosing one
                                                         fills L, W, H and the weight below (the largest the size allows), which can be edited --}}
                                                    @php $sizeGroups = ($locked ?? false) || ($item['sub_category'] ?? '') === \App\Filament\Pages\CreateOrder::OTHER_PRODUCT ? [] : $this->sizeBandGroups((string) ($item['sub_category'] ?? '')); $sizeBands = array_merge(...array_map('array_values', array_values($sizeGroups)) ?: [[]]); @endphp
                                                    @if ($sizeBands !== [])
                                                        <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.size_band" class="ow-select" aria-label="Size" title="Choose one of this product's sizes: its L, W, H and weight are filled in below and can be edited">
                                                            <option value="">— Choose a size ({{ count($sizeBands) }}) to fill L, W, H —</option>
                                                            {{-- a heading per product, its sizes from the smallest to the biggest (client, 7 Dec 2026) --}}
                                                            @foreach ($sizeGroups as $sizeProduct => $sizeRows)
                                                                <optgroup label="{{ $sizeProduct }}">
                                                                    @foreach ($sizeRows as $id => $label)
                                                                        <option value="{{ $id }}">{{ $label }}</option>
                                                                    @endforeach
                                                                </optgroup>
                                                            @endforeach
                                                        </select>
                                                    @endif
                                                    @if (($item['sub_category'] ?? '') === \App\Filament\Pages\CreateOrder::OTHER_PRODUCT)
                                                        <input type="text" wire:model.live.debounce.600ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.item_name" class="ow-input" placeholder="Product name" aria-label="Product name" autocomplete="off">
                                                    @endif
                                                @elseif ($kind !== '')
                                                    {{-- type, then sub-category, then the product of that sub-category (user, 25 Oct 2026) --}}
                                                    @php $sub = (string) ($item['sub_category'] ?? ''); @endphp
                                                    <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.sub_category" class="ow-select" aria-label="Sub-category">
                                                        <option value="">— Sub-category —</option>
                                                        @foreach ($subOptions[$kind] ?? [] as $value => $label)
                                                            <option value="{{ $value }}">{{ $label }}</option>
                                                        @endforeach
                                                        <option value="{{ \App\Filament\Pages\CreateOrder::OTHER_PRODUCT }}">Others</option>
                                                    </select>
                                                    @if ($sub === \App\Filament\Pages\CreateOrder::OTHER_PRODUCT)
                                                        {{-- a product not in the system: named here, kept on this order only --}}
                                                        <input type="text" wire:model.live.debounce.600ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.item_name" class="ow-input" placeholder="Product name" aria-label="Product name" autocomplete="off">
                                                    @elseif ($sub !== '' && $kind === 'item')
                                                        {{-- the item itself (user, 2 Nov 2026): Cable → Cable Drum / Coil; its size band comes from the sizes below --}}
                                                        <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.base_item" class="ow-select" aria-label="Item">
                                                            <option value="">— Select item —</option>
                                                            @foreach ($this->baseItemOptions($sub) as $key => $label)
                                                                <option value="{{ $key }}">{{ $label }}</option>
                                                            @endforeach
                                                        </select>
                                                    @elseif ($sub !== '')
                                                        <select wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.catalog_key" class="ow-select" aria-label="Product">
                                                            <option value="">— Select {{ $kind === 'lorry' ? 'lorry' : 'item' }} —</option>
                                                            @foreach ($this->kindProductOptions($kind, $sub) as $key => $label)
                                                                <option value="{{ $key }}">{{ $label }}</option>
                                                            @endforeach
                                                        </select>
                                                    @else
                                                        <select class="ow-select" disabled aria-label="Product"><option>Choose the sub-category first</option></select>
                                                    @endif
                                                @else
                                                    <select class="ow-select" disabled aria-label="Product"><option>Choose the type first</option></select>
                                                @endif
                                            </div>
                                            @php
                                                // the sizes asked: a Measurement row L, W, H and weight; an Item row those its bands use (Cable Drum: L and weight)
                                                $dims = match (true) {
                                                    // Others (a product not in the system): its size and weight can be keyed too, not required here
                                                    // (client, 18 Dec 2026; the customer portal requires them); not a chartered lorry, not a quotation
                                                    ($item['sub_category'] ?? '') === \App\Filament\Pages\CreateOrder::OTHER_PRODUCT => $isQuote || $kind === 'lorry' ? [] : ['length', 'width', 'height', 'weight'],
                                                    $kind === 'measurement' => ['length', 'width', 'height', 'weight'],
                                                    // every Item asks L, W, H and weight on an order, optional (client, 19 Dec 2026, Question 3): the
                                                    // sizes its bands use set the price, the others are kept as information; a quotation asks its bands' only
                                                    $kind === 'item' && filled($item['base_item'] ?? null) => $isQuote ? $this->itemLimits((string) $item['sub_category'], (string) $item['base_item']) : ['length', 'width', 'height', 'weight'],
                                                    default => [],
                                                };
                                            @endphp
                                            @if ($dims !== [])
                                                <div class="ow-dims">
                                                    {{-- Create quotation: L, W, H as min – max ranges (user, 28 Oct 2026), required; Create order: one value each,
                                                         optional (user, 2 Nov 2026) — the size band they fit sets the price, else the price is keyed in --}}
                                                    {{-- a cable drum: its L is its diameter, optional (client, 16 Dec 2026, Question 6) --}}
                                                    @php $drum = $kind === 'item' && filled($item['base_item'] ?? null) && $this->drumItem((string) $item['sub_category'], (string) $item['base_item']); @endphp
                                                    @foreach (array_intersect_key(['length' => $drum ? 'Diameter (cm) · optional' : 'L (cm)', 'width' => 'W (cm)', 'height' => 'H (cm)'], array_flip($dims)) as $dim => $dimLabel)
                                                        <div class="ow-dim">
                                                            <span>{{ $dimLabel }}</span>
                                                            @if ($isQuote && $kind === 'measurement')
                                                                <div class="ow-dim-range">
                                                                    <input type="text" inputmode="decimal" autocomplete="off" placeholder="Min" aria-label="{{ $dimLabel }} min" wire:model.live.debounce.600ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.{{ $dim }}" class="ow-input" x-on:input="$el.value = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1')">
                                                                    <span aria-hidden="true">–</span>
                                                                    <input type="text" inputmode="decimal" autocomplete="off" placeholder="Max" aria-label="{{ $dimLabel }} max" wire:model.live.debounce.600ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.{{ $dim }}_max" class="ow-input" x-on:input="$el.value = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1')">
                                                                </div>
                                                            @else
                                                                <input type="text" inputmode="decimal" autocomplete="off" aria-label="{{ $dimLabel }}" wire:model.live.debounce.600ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.{{ $dim }}" class="ow-input" x-on:input="$el.value = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1')" @disabled($locked)>
                                                                @error($ep.'pairs.'.$i.'.items.'.$j.'.'.$dim)<div class="ow-field-error">{{ $message }}</div>@enderror
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                    @if (in_array('weight', $dims, true))
                                                    <label class="ow-dim">
                                                        <span>Weight (kg)</span>
                                                        <input type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.600ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.weight" class="ow-input" x-on:input="$el.value = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1')" @disabled($locked)>
                                                    </label>
                                                    @endif
                                                </div>
                                                @php $sizeNote = ($item['sub_category'] ?? '') === \App\Filament\Pages\CreateOrder::OTHER_PRODUCT ? '' : ($kind === 'measurement' ? $this->measurementNote($item) : $this->itemNote($item)); @endphp
                                                @if ($sizeNote !== '')
                                                <div class="ow-price-hint">{{ $sizeNote }}</div>
                                                @endif
                                            @endif
                                        @endif
                                        @error($ep.'pairs.'.$i.'.items.'.$j.'.item_name')<div class="ow-field-error">{{ $message }}</div>@enderror
                                    </td>
                                    <td style="width:7rem">
                                        <input type="number" min="1" step="1" inputmode="numeric" x-on:keydown="if (['.', ',', 'e', 'E', '-', '+'].includes($event.key)) $event.preventDefault()" wire:model.live.debounce.500ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.quantity" class="ow-input" @disabled(($item['line_type'] ?? 'uom') !== 'uom')>
                                        @error($ep.'pairs.'.$i.'.items.'.$j.'.quantity')<div class="ow-field-error">{{ $message }}</div>@enderror
                                    </td>
                                    @unless ($isQuote)
                                    <td style="min-width:7.5rem">
                                        {{-- photos of this product: saved ones and the ones picked now (click a tile to view it) --}}
                                        @php $newItemPhotos = $this->newPhotos($i, $j); @endphp
                                        <div class="ow-item-photos">
                                            @foreach ($item['existing_photos'] ?? [] as $photo)
                                                <a href="{{ $photo['url'] }}" target="_blank" rel="noopener" class="ow-item-photo" data-og-view data-url="{{ $photo['url'] }}" data-name="{{ $photo['name'] }}" data-image="{{ $photo['is_image'] ? '1' : '0' }}" title="{{ $photo['name'] }}">
                                                    @if ($photo['is_image'])<img src="{{ $photo['url'] }}" alt="{{ $photo['name'] }}" loading="lazy">@else{{ strtoupper(pathinfo($photo['name'], PATHINFO_EXTENSION) ?: 'FILE') }}@endif
                                                </a>
                                            @endforeach
                                            @foreach ($newItemPhotos as $k => $photo)
                                                <span class="ow-item-photo ow-item-photo-new" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-item-{{ $j }}-photo-{{ $k }}" @if ($photo['url']) data-og-view data-url="{{ $photo['url'] }}" data-name="{{ $photo['name'] }}" data-image="1" tabindex="0" role="button" @endif title="{{ $photo['name'] }} · new">
                                                    @if ($photo['url'])<img src="{{ $photo['url'] }}" alt="{{ $photo['name'] }}">@else{{ strtoupper(pathinfo($photo['name'], PATHINFO_EXTENSION) ?: 'FILE') }}@endif
                                                    @unless ($locked)
                                                        <button type="button" wire:click="inOrder({{ $oi }}, 'removePhoto', {{ $i }}, {{ $j }}, {{ $k }})" class="ow-item-photo-x" title="Remove" aria-label="Remove {{ $photo['name'] }}">✕</button>
                                                    @endunless
                                                </span>
                                            @endforeach
                                            @unless ($locked)
                                                <label class="ow-item-photo-add" title="Add photos (JPG, PNG, WEBP or PDF · up to 8 MB each)">
                                                    <input type="file" wire:model="photoUploads.{{ $oi }}.{{ $i }}.{{ $j }}" multiple accept="image/*,application/pdf" aria-label="Add photos for {{ $item['item_name'] ?: 'this product' }}" x-on:livewire-upload-finish="$el.value = ''" x-on:livewire-upload-error="$el.value = ''">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                                                </label>
                                            @endunless
                                        </div>
                                        <div wire:loading wire:target="photoUploads.{{ $oi }}.{{ $i }}.{{ $j }}" class="ow-note">Uploading…</div>
                                        @error($ep.'pairs.'.$i.'.items.'.$j.'.photos')<div class="ow-field-error">{{ $message }}</div>@enderror
                                        @error($ep.'pairs.'.$i.'.items.'.$j.'.photos.*')<div class="ow-field-error">{{ $message }}</div>@enderror
                                    </td>
                                    @endunless
                                    <td class="ow-num" style="width:15rem;white-space:normal">
                                        @if (! $showPrices)
                                            <span class="ow-note">Select a salesperson to see prices</span>
                                        @elseif ($item['unit_price'] !== null)
                                            {{-- the customer's special price, else the default price, filled in and editable (editing: the record's price) --}}
                                            <label class="ow-manual-price">
                                                <span>RM</span>
                                                <input type="text" inputmode="decimal" autocomplete="off" x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v" x-on:blur="const n = parseFloat($el.value); if ($el.value.trim() !== '' && ! isNaN(n) && $el.value !== n.toFixed(2)) { $el.value = n.toFixed(2); $el.dispatchEvent(new Event('input')) }" wire:model.live.debounce.500ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.manual_price" class="ow-input ow-price-input" placeholder="{{ number_format((float) $item['unit_price'], 2, '.', '') }}" aria-label="Unit price for {{ $item['item_name'] }}" @disabled($locked)>
                                            </label>
                                            @php $sourceLabel = match ($item['source'] ?? null) { 'special' => 'Special price', 'master' => 'Default price', default => null }; @endphp
                                            @if ($item['price_edited'] ?? false)
                                                <div class="ow-price-hint ow-price-diff">Changed · {{ $sourceLabel ?? 'Current price' }} RM {{ number_format((float) $item['unit_price'], 2) }}</div>
                                            @elseif ($sourceLabel || $item['tier'])
                                                <div class="ow-price-hint">
                                                    @if ($sourceLabel)<span @class(['ow-price-special' => ($item['source'] ?? null) === 'special'])>{{ $sourceLabel }}</span>@endif{{ $sourceLabel && $item['tier'] ? ' · ' : '' }}{{ $item['tier'] }}
                                                </div>
                                            @endif
                                            @error($ep.'pairs.'.$i.'.items.'.$j.'.manual_price')<div class="ow-field-error">{{ $message }}</div>@enderror
                                        @elseif (filled($item['item_name']) && blank($pair['to_location_id']))
                                            <span class="ow-note">Select the "To" location</span>
                                        @elseif (filled($item['item_name']))
                                            {{-- no special / price-list rate: the price is keyed in here (blank = priced later under Items & pricing) --}}
                                            <label class="ow-manual-price">
                                                <span>RM</span>
                                                <input type="text" inputmode="decimal" autocomplete="off" x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v" x-on:blur="const n = parseFloat($el.value); if ($el.value.trim() !== '' && ! isNaN(n) && $el.value !== n.toFixed(2)) { $el.value = n.toFixed(2); $el.dispatchEvent(new Event('input')) }" wire:model.live.debounce.500ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.manual_price" class="ow-input ow-price-input" placeholder="0.00" aria-label="Unit price for {{ $item['item_name'] }}" @disabled($locked)>
                                            </label>
                                            <div class="ow-price-hint ow-price-diff">{{ match (true) {
                                                ($item['no_band'] ?? false) => 'No size band fits · key in the price',
                                                ($item['sub_category'] ?? '') === \App\Filament\Pages\CreateOrder::OTHER_PRODUCT => 'Not in the system · for this order only · key in the price',
                                                ($item['kind'] ?? '') === 'measurement' && blank($item['catalog_key'] ?? null) => 'Enter L, W, H and weight for the list price, or key in the price',
                                                default => 'No rate for this location · key in the price',
                                            } }}</div>
                                            @error($ep.'pairs.'.$i.'.items.'.$j.'.manual_price')<div class="ow-field-error">{{ $message }}</div>@enderror
                                        @else
                                            <span class="ow-note">—</span>
                                        @endif
                                    </td>
                                    <td class="ow-num" style="width:9rem">
                                        @if ($showPrices && filled($item['item_name']) && ! $locked && ! $isQuote)
                                            {{-- the line total can be keyed in (client, 2 Nov 2026: "2 cartons = RM 24"): the unit price follows --}}
                                            <label class="ow-manual-price">
                                                <span>RM</span>
                                                <input type="text" inputmode="decimal" autocomplete="off" x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v" x-on:blur="const n = parseFloat($el.value); if ($el.value.trim() !== '' && ! isNaN(n) && $el.value !== n.toFixed(2)) { $el.value = n.toFixed(2); $el.dispatchEvent(new Event('input')) }" wire:model.live.debounce.500ms="orders.{{ $oi }}.pairs.{{ $i }}.items.{{ $j }}.line_total" class="ow-input ow-price-input" placeholder="0.00" aria-label="Line total for {{ $item['item_name'] }}" title="Key in the total of this line: the unit price becomes total ÷ quantity">
                                            </label>
                                            @error($ep.'pairs.'.$i.'.items.'.$j.'.line_total')<div class="ow-field-error">{{ $message }}</div>@enderror
                                        @else
                                            {{ $showPrices && $this->effectivePrice($item) !== null ? 'RM '.number_format($totals['lines'][$i][$j] ?? 0, 2) : '—' }}
                                        @endif
                                    </td>
                                    <td style="width:4.5rem;white-space:nowrap">
                                        <span class="ow-row-actions">
                                            @if (! $locked && filled($form['customer_id'] ?? null) && filled($item['item_name'] ?? null))
                                                {{-- previous records of this product for the customer (information only) --}}
                                                <button type="button" wire:click="mountAction('productHistory', { order: {{ $oi }}, pair: {{ $i }}, item: {{ $j }} })" class="ow-icon-btn" title="Prices &amp; previous records of this product" aria-label="Previous records of {{ $item['item_name'] }} for this customer">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/><path d="M12 7v5l3 2"/></svg>
                                                </button>
                                            @endif
                                            @if (count($pair['items']) > 1 && ! $locked)
                                                <button type="button" wire:click="inOrder({{ $oi }}, 'removeItem', {{ $i }}, {{ $j }})" class="ow-btn-link" title="Remove" style="color:#b91c1c">✕</button>
                                            @endif
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (! $locked)
                    <button type="button" wire:click="inOrder({{ $oi }}, 'addItem', {{ $i }})" class="ow-btn-link" style="margin-top:.5rem">+ Add product</button>
                @endif

                {{-- price list minimum (pick-up / construction site / drop-off): a lower total is topped up --}}
                @php $minimum = $totals['minimums'][$i] ?? null; @endphp
                {{-- Multiple consignees (user, 10 Nov 2026): the route's extra drop-off charge for each consignee after the first --}}
                @if ($minimum && ($minimum['extra_total'] ?? 0) > 0)
                    <div class="ow-minimum-charge">
                        <span><strong>Extra drop-off charge</strong> · {{ $minimum['extra_note'] }}</span>
                        <strong>+ RM {{ number_format($minimum['extra_total'], 2) }}</strong>
                    </div>
                @endif
                @if ($minimum && $minimum['top_up'] > 0)
                    <div class="ow-minimum-charge">
                        <span><strong>Minimum charge</strong> · {{ $minimum['label'] }} RM {{ number_format($minimum['minimum'], 2) }} (products RM {{ number_format($minimum['subtotal'], 2) }})</span>
                        <strong>+ RM {{ number_format($minimum['top_up'], 2) }}</strong>
                    </div>
                @endif
                {{-- extra charges (client, 21 Dec 2026: forklift, manpower ... no fixed amount): a name, chosen or typed,
                     and an amount each; on top of the record, not counted towards the minimum charge --}}
                @unless ($isQuote)
                    <div class="ow-field" style="margin-top:.6rem" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-extra">
                        <label>Extra charges <span class="ow-note">· forklift, manpower ... added on top, not counted in the minimum charge</span></label>
                        @foreach (($pair['extra_charges'] ?? []) as $x => $charge)
                            <div style="display:flex;gap:.4rem;margin-bottom:.3rem;align-items:center" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-extra-{{ $x }}">
                                <input type="text" list="ow-extra-charge-names" maxlength="60" class="ow-input" style="flex:1 1 12rem" placeholder="Choose or type: Forklift, Manpower ..." aria-label="Extra charge {{ $x + 1 }}" wire:model.blur="orders.{{ $oi }}.pairs.{{ $i }}.extra_charges.{{ $x }}.name" @disabled($locked)>
                                <span class="ow-note">RM</span><input type="number" min="0" step="0.01" class="ow-input" style="flex:0 0 8rem;text-align:right" placeholder="0.00" aria-label="Amount of extra charge {{ $x + 1 }}" wire:model.live.debounce.500ms="orders.{{ $oi }}.pairs.{{ $i }}.extra_charges.{{ $x }}.amount" @disabled($locked)>
                                @unless ($locked)<button type="button" class="ow-btn-link" wire:click="inOrder({{ $oi }}, 'removeExtraCharge', {{ $i }}, {{ $x }})">Remove</button>@endunless
                            </div>
                        @endforeach
                        @unless ($locked)<button type="button" class="ow-btn-link" wire:click="inOrder({{ $oi }}, 'addExtraCharge', {{ $i }})">+ Add extra charge</button>@endunless
                        <datalist id="ow-extra-charge-names"><option value="Forklift"><option value="Manpower"><option value="Crane"><option value="Waiting time"></datalist>
                    </div>
                @endunless
                {{-- below the minimum charge, approved by a director (user, 19 Dec 2026): who holds
                     "orders.below_minimum" takes the minimum charge off this block --}}
                @if ($minimum && ((float) $minimum['top_up'] > 0 || (float) ($minimum['waived'] ?? 0) > 0) && ($this->canWaiveMinimum() || (float) ($minimum['waived'] ?? 0) > 0))
                    <label class="ow-minimum-charge" style="gap:.5rem;justify-content:flex-start;cursor:pointer;">
                        <input type="checkbox" wire:model.live="orders.{{ $oi }}.pairs.{{ $i }}.no_minimum" @disabled(! $this->canWaiveMinimum() || $locked)>
                        <span>No minimum charge{{ (float) ($minimum['waived'] ?? 0) > 0 ? ' · RM '.number_format((float) $minimum['waived'], 2).' not charged' : '' }}</span>
                    </label>
                @endif

                {{-- photos / DO attachments saved for this consignor & consignee before photos were kept per product (read-only) --}}
                @php $savedPhotos = $pair['existing_photos'] ?? []; @endphp
                @if ($savedPhotos !== [])
                <div class="ow-field" style="margin-top:.85rem" wire:key="ow-o{{ $oi }}-pair-{{ $i }}-photos">
                    <label>Photos / DO attachments saved with this record</label>
                        <div class="ow-photo-grid">
                            @foreach ($savedPhotos as $photo)
                                <a href="{{ $photo['url'] }}" target="_blank" rel="noopener" class="ow-photo" data-og-view data-url="{{ $photo['url'] }}" data-name="{{ $photo['name'] }}" data-image="{{ $photo['is_image'] ? '1' : '0' }}" title="{{ $photo['name'] }}">
                                    @if ($photo['is_image'])
                                        <img src="{{ $photo['url'] }}" alt="{{ $photo['name'] }}" loading="lazy">
                                    @else
                                        <span class="ow-photo-file">{{ strtoupper(pathinfo($photo['name'], PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                                    @endif
                                    <span class="ow-photo-name">{{ $photo['name'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    <div class="ow-note">New photos are added per product in the table above.</div>
                </div>
                @endif

                {{-- notes (user, 27 Oct 2026): the driver's go on the CSN, the admin's stay internal --}}
                <div class="ow-fgrid ow-fgrid-2" style="margin-top:.85rem">
                    <div class="ow-field">
                        <label>Driver notes</label>
                        <textarea wire:model="orders.{{ $oi }}.pairs.{{ $i }}.instructions" rows="2" class="ow-textarea" style="resize:vertical" placeholder="e.g. Call before delivery"></textarea>
                    </div>
                    <div class="ow-field">
                        <label>Admin notes</label>
                        <textarea wire:model="orders.{{ $oi }}.pairs.{{ $i }}.admin_notes" rows="2" class="ow-textarea" style="resize:vertical" placeholder="For the office only"></textarea>
                    </div>
                </div>
                @if ($editing)</fieldset>@endif
            </div>
        @endforeach

        @if ($this->canAddPair())
            <div>
                <button type="button" wire:click="inOrder({{ $oi }}, 'addPair')" class="ow-btn">+ Add another consignor &amp; consignee</button>
            </div>
        @endif
        @endif

        </div>
        @endforeach
        @php
            // the page logic is back on the order it was working on
            $this->useOrder($workingOrder);
            $pairs = $this->orders[$workingOrder]['pairs'] ?? [];
        @endphp

        {{-- files saved earlier for the whole order (customer portal upload / the order-level upload used before
             photos were kept per consignor & consignee): read-only, shown on every record of the order --}}
        @if ($editing && ($sharedFiles = $this->existingAttachments()) !== [])
            <div class="ow-card ow-card-pad">
                <div class="ow-card-title">Order photos / DO attachments (whole order)</div>
                <div class="ow-photo-grid">
                    @foreach ($sharedFiles as $photo)
                        <a href="{{ $photo['url'] }}" target="_blank" rel="noopener" class="ow-photo" data-og-view data-url="{{ $photo['url'] }}" data-name="{{ $photo['name'] }}" data-image="{{ $photo['is_image'] ? '1' : '0' }}" title="{{ $photo['name'] }}">
                            @if ($photo['is_image'])
                                <img src="{{ $photo['url'] }}" alt="{{ $photo['name'] }}" loading="lazy">
                            @else
                                <span class="ow-photo-file">{{ strtoupper(pathinfo($photo['name'], PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                            @endif
                            <span class="ow-photo-name">{{ $photo['name'] }}</span>
                        </a>
                    @endforeach
                </div>
                <p class="ow-note">Saved for the whole order. New photos are added per product in each consignor &amp; consignee section above.</p>
            </div>
        @endif

        {{-- a quotation has no total (user, 21 Oct 2026): its products' quantity ranges are the prices offered --}}

        {{-- amount summary: every order of the page and the total of all --}}
        @unless ($editing || $isQuote)
            @php $grand = collect($pageOrders)->filter(fn ($o) => ($o['summary']['priced'] ?? false))->sum(fn ($o) => (float) ($o['summary']['total'] ?? 0)); @endphp
            <div class="ow-card ow-card-pad">
                <div class="ow-card-title">{{ $isQuote ? 'Quotation amount' : 'Amount summary' }}</div>
                <div class="ow-table-wrap">
                    <table class="ow-price-table ow-order-summary">
                        <thead>
                            <tr>
                                @unless ($isQuote)<th class="ow-pay-col">Pay now</th>@endunless
                                <th>{{ $isQuote ? 'Quotation' : 'Order' }}</th>
                                <th>{{ $isQuote ? 'Customer / lead' : 'Customer' }}</th>
                                <th>Consignor &amp; consignee</th>
                                <th>Payment term</th>
                                <th class="ow-num">Products</th>
                                <th class="ow-num">Minimum / extra charges</th>
                                <th class="ow-num">SST</th>
                                <th class="ow-num">Total</th>
                                @unless ($isQuote)<th>Payment</th>@endunless
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pageOrders as $order)
                                @php $s = $order['summary']; @endphp
                                <tr style="--ow-order-color: {{ $order['color'] }}" x-on:click="document.getElementById('ow-order-section1-{{ $order['index'] }}')?.scrollIntoView({ behavior: 'smooth', block: 'start' })" title="Go to order {{ $order['number'] }}">
                                    @unless ($isQuote)
                                    <td class="ow-pay-col" x-on:click.stop>
                                        <input type="checkbox" @checked($s['pay_now'] ?? false) @disabled(($s['cash_records'] ?? 0) === 0 && ! ($s['pay_now'] ?? false)) wire:click.stop="togglePayOrder({{ $order['index'] }})" title="{{ ($s['cash_records'] ?? 0) === 0 ? 'Needs a consignor & consignee with the Cash payment term' : 'Record the payment of this order now (its Cash records)' }}" aria-label="Pay order {{ $order['number'] }} now">
                                    </td>
                                    @endunless
                                    <td><span class="ow-order-dot" aria-hidden="true"></span> {{ $isQuote ? ($this->quoteNumber() ?? 'New quotation') : 'Order '.$order['number'] }}</td>
                                    <td>{{ $s['customer'] ?? '—' }}</td>
                                    <td>{{ $s['records'] ?? 0 }}</td>
                                    <td>{{ implode(', ', $s['terms'] ?? []) ?: '—' }}</td>
                                    @if ($s['priced'] ?? false)
                                        <td class="ow-num">RM {{ number_format((float) $s['items'], 2) }}</td>
                                        <td class="ow-num">{{ (float) $s['minimum'] > 0 ? 'RM '.number_format((float) $s['minimum'], 2) : '—' }}</td>
                                        <td class="ow-num">{{ (float) ($s['sst'] ?? 0) > 0 ? 'RM '.number_format((float) $s['sst'], 2) : '—' }}</td>
                                        <td class="ow-num"><strong>RM {{ number_format((float) $s['total'], 2) }}</strong></td>
                                    @else
                                        <td class="ow-num" colspan="4"><span class="ow-note">Not priced · assign a salesperson</span></td>
                                    @endif
                                    @unless ($isQuote)<td>{{ ($s['pay_now'] ?? false) ? 'Pay now · '.(($s['priced'] ?? false) ? 'RM '.number_format((float) ($s['cash_total'] ?? 0), 2) : 'not priced') : '—' }}</td>@endunless
                                </tr>
                                {{-- its consignor & consignee records, each with its own amount (user, 9 Dec 2026) --}}
                                @if (count($s['rows'] ?? []) > 1)
                                    @foreach ($s['rows'] as $n => $r)
                                        <tr class="ow-summary-record" x-on:click="document.getElementById('ow-order-section1-{{ $order['index'] }}')?.scrollIntoView({ behavior: 'smooth', block: 'start' })">
                                            @unless ($isQuote)<td></td>@endunless
                                            <td></td>
                                            <td colspan="2">{{ $n + 1 }}. {{ trim($r['parties']) === '→' ? 'Consignor & consignee '.($n + 1) : $r['parties'] }}</td>
                                            <td>{{ $r['term'] ?? '—' }}</td>
                                            @if ($s['priced'] ?? false)
                                                <td class="ow-num">RM {{ number_format($r['items'], 2) }}</td>
                                                <td class="ow-num">{{ $r['minimum'] > 0 ? 'RM '.number_format($r['minimum'], 2) : '—' }}</td>
                                                <td class="ow-num">{{ $r['sst'] > 0 ? 'RM '.number_format($r['sst'], 2) : '—' }}</td>
                                                <td class="ow-num">RM {{ number_format($r['total'], 2) }}</td>
                                            @else
                                                <td colspan="4"></td>
                                            @endif
                                            @unless ($isQuote)<td></td>@endunless
                                        </tr>
                                    @endforeach
                                @endif
                            @endforeach
                        </tbody>
                        @if ($multiOrder)
                            <tfoot>
                                <tr>
                                    <td colspan="7"><strong>All {{ count($pageOrders) }} orders</strong></td>
                                    <td class="ow-num"><strong>RM {{ number_format($grand, 2) }}</strong></td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        @endunless

        {{-- one payment for every order ticked "Pay now" in the Amount summary: their Cash records are confirmed, paid in
             full and billed (Cash Bill + CSN) on save --}}
        @unless ($editing || $isQuote)
            @php $paying = collect($pageOrders)->filter(fn ($o) => $o['summary']['pay_now'] ?? false)->values(); @endphp
            <div class="ow-card ow-card-pad">
                <div class="ow-card-title">Payment</div>
                @if ($paying->isEmpty())
                    <p class="ow-note">Tick <strong>Pay now</strong> for each order paid now. Their Cash consignor &amp; consignee records are confirmed for the customer and paid; fully paid, their Cash Bill and CSN are created on save.</p>
                @else
                    <div class="ow-pay-list">
                        @foreach ($paying as $order)
                            <span class="ow-pay-chip" style="--ow-order-color: {{ $order['color'] }}"><span class="ow-order-dot" aria-hidden="true"></span> Order {{ $order['number'] }} · {{ $order['summary']['customer'] ?? 'no customer yet' }} · {{ ($order['summary']['priced'] ?? false) ? 'RM '.number_format((float) ($order['summary']['cash_total'] ?? 0), 2) : 'not priced' }}</span>
                        @endforeach
                        <strong class="ow-pay-total">Total RM {{ number_format((float) $paying->sum(fn ($o) => ($o['summary']['priced'] ?? false) ? (float) ($o['summary']['cash_total'] ?? 0) : 0), 2) }}</strong>
                    </div>
                    @error('payment.record')<div class="ow-field-error">{{ $message }}</div>@enderror
                    {{-- the customer's extra money of a voided order (user, 12 Dec 2026): a tick box to pay with it --}}
                    @php $extraMoney = array_sum($this->extraMoney()); $creditParts = $this->creditParts(); $payDuesNow = $this->payDues(); @endphp
                    @if ($extraMoney > 0)
                        <label style="display:flex;align-items:center;gap:.5rem;margin-top:.7rem;font-size:.85rem;font-weight:600">
                            <input type="checkbox" wire:model.live="payment.use_credit">
                            <span>This customer has extra money of RM {{ number_format($extraMoney, 2) }} from a voided order. Use it for this order</span>
                        </label>
                        @if ($creditParts !== [])
                            <div class="ow-note" style="margin-top:.25rem">Extra money used RM {{ number_format(array_sum($creditParts), 2) }} · left to pay RM {{ number_format(array_sum($payDuesNow), 2) }}</div>
                        @endif
                    @endif
                    @php $payPlan = $this->paymentPlan(); @endphp
                    {{-- the amount received: blank = in full; less = split over the orders (partial); more = change --}}
                    <div class="ow-fgrid" style="margin-top:.85rem">
                        <div class="ow-field">
                            <label>Amount received (RM)</label>
                            <input type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.500ms="payment.amount_received" x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v" class="ow-input" placeholder="{{ number_format($payPlan['total'], 2, '.', '') }}">
                            <div class="ow-note">Blank = the full amount (RM {{ number_format($payPlan['total'], 2) }}).</div>
                            @error('payment.amount_received')<div class="ow-field-error">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    @if (! $payPlan['full'] && $payPlan['received'] > 0)
                        <div class="ow-pay-split">
                            <div class="ow-note">Received <strong>RM {{ number_format($payPlan['received'], 2) }}</strong> of RM {{ number_format($payPlan['total'], 2) }}: enter how much goes to each order. An order paid less than its total is a partial payment: it stays <strong>Pending payment</strong> (no CSN yet).</div>
                            <table class="ow-price-table" style="margin-top:.4rem">
                                <thead><tr><th>Order</th><th class="ow-num">Cash total</th><th class="ow-num">Paying (RM)</th></tr></thead>
                                <tbody>
                                    @foreach ($paying as $order)
                                        @php $payKey = 'o'.$order['index']; $payDue = (float) ($payDuesNow[$payKey] ?? ($order['summary']['cash_total'] ?? 0)); $payAmt = $payPlan['amounts'][$payKey] ?? 0; @endphp
                                        <tr wire:key="ow-pay-split-{{ $order['index'] }}">
                                            <td><span class="ow-order-dot" style="--ow-order-color: {{ $order['color'] }}" aria-hidden="true"></span> Order {{ $order['number'] }} · {{ $order['summary']['customer'] ?? '—' }}</td>
                                            <td class="ow-num">RM {{ number_format($payDue, 2) }}</td>
                                            <td class="ow-num" style="width:11rem">
                                                <input type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.500ms="payment.allocations.{{ $payKey }}" x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v" class="ow-input ow-price-input" aria-label="Paying for order {{ $order['number'] }}">
                                                @if ($payPlan['errors'][$payKey] ?? null)
                                                    <div class="ow-field-error">{{ $payPlan['errors'][$payKey] }}</div>
                                                @elseif ($payAmt > 0 && $payAmt < $payDue - 0.004)
                                                    <div class="ow-price-hint">partial · RM {{ number_format($payDue - $payAmt, 2) }} left</div>
                                                @elseif ($payAmt <= 0)
                                                    <div class="ow-price-hint">not paid now</div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            <div @class(['ow-pay-split-sum', 'ow-price-diff' => abs($payPlan['left']) >= 0.005])>
                                Given RM {{ number_format($payPlan['allocated'], 2) }}{{ abs($payPlan['left']) >= 0.005 ? ' · RM '.number_format(abs($payPlan['left']), 2).($payPlan['left'] > 0 ? ' still to give' : ' too much') : ' · all of it given' }}
                            </div>
                        </div>
                    @elseif ($payPlan['change'] > 0.004)
                        <div class="ow-pay-change">Change to give back to the customer: <strong>RM {{ number_format($payPlan['change'], 2) }}</strong></div>
                    @endif
                    <div class="ow-fgrid" style="margin-top:.85rem">
                        <div class="ow-field">
                            <label>Payment method <span class="ow-req">*</span></label>
                            <select wire:model.live="payment.method" class="ow-select">
                                @foreach ($this->paymentMethodOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('payment.method')<div class="ow-field-error">{{ $message }}</div>@enderror
                        </div>
                        <div class="ow-field">
                            <label>Payment date <span class="ow-req">*</span></label>
                            <input type="date" wire:model="payment.payment_date" max="{{ now()->toDateString() }}" class="ow-input">
                            @error('payment.payment_date')<div class="ow-field-error">{{ $message }}</div>@enderror
                        </div>
                        <div class="ow-field">
                            <label>Reference (optional)</label>
                            <input type="text" wire:model="payment.reference" class="ow-input" placeholder="e.g. bank reference / receipt no." autocomplete="off">
                            @error('payment.reference')<div class="ow-field-error">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="ow-field" style="margin-top:.75rem">
                        <label>Payment proof (slip / receipt)</label>
                        <input type="file" wire:model="paymentProofs" multiple accept="image/*,application/pdf" class="ow-input">
                        <div wire:loading wire:target="paymentProofs" class="ow-note">Uploading…</div>
                        @if ($paymentProofs !== [])
                            <div class="ow-pay-proofs">
                                @foreach ($paymentProofs as $k => $proof)
                                    <span class="ow-pill ow-pill-gray" wire:key="ow-proof-{{ $k }}">{{ method_exists($proof, 'getClientOriginalName') ? $proof->getClientOriginalName() : 'file' }} <button type="button" wire:click="removePaymentProof({{ $k }})" title="Remove" aria-label="Remove this proof">✕</button></span>
                                @endforeach
                            </div>
                        @endif
                        @error('paymentProofs.*')<div class="ow-field-error">{{ $message }}</div>@enderror
                    </div>
                    @if (in_array($payment['method'] ?? '', ['cash', 'counter'], true))
                        <p class="ow-note" style="margin-top:.6rem">Cash / Pay at Counter payments need a second user to approve them before the Cash Bill and CSN are created (two approval levels). Bank transfer, online, e-wallet and cheque go straight to CSN created.</p>
                    @endif
                @endif
            </div>
        @endunless

        {{-- a billed order whose total goes down (client, via user 14 Dec 2026): its own line above the buttons, at the
             right (user, 15 Dec 2026; it stood between Cancel and Save) --}}
        {{-- an edit that waits for approval (client, 15 Dec 2026): its reason, asked here --}}
        @if ($editing && ! $viewOnly && ($this->forApproval ?? false))
            <div style="display:flex;justify-content:flex-end;align-items:center;flex-wrap:wrap;gap:.4rem .7rem;margin:.2rem 0 .5rem;font-size:.82rem;font-weight:600">
                <label for="ow-edit-reason">Reason for the edit <span style="color:rgb(220 38 38)">*</span></label>
                <input id="ow-edit-reason" type="text" maxlength="500" wire:model="editReason" class="ow-input" style="flex:0 1 26rem;min-width:14rem" placeholder="Why the order is changed">
            </div>
        @endif
        @if ($editing && ! $viewOnly && method_exists($this, 'amendBillChoice') && ($amendBill = $this->amendBillChoice()) && $amendBill['paid'])
            <div style="display:flex;justify-content:flex-end;align-items:center;flex-wrap:wrap;gap:.4rem 1.1rem;margin:.2rem 0 .5rem;font-size:.82rem;font-weight:600">
                @if ($amendBill['paid'])
                    <label style="display:inline-flex;align-items:center;gap:.4rem;cursor:pointer"><input type="checkbox" wire:model="amendRefundNote"> Create refund note</label>
                @endif
            </div>
        @endif
        <div class="ow-footer-bar">
            <div class="ow-footer-meta">
                @php $footerTotal = collect($pageOrders)->filter(fn ($o) => ($o['summary']['priced'] ?? false))->sum(fn ($o) => (float) ($o['summary']['total'] ?? 0)); @endphp
                @unless ($isQuote)
                    Price: {{ $footerTotal > 0 ? 'RM '.number_format($footerTotal, 2).($multiOrder ? ' ('.count($pageOrders).' orders)' : '') : 'Not priced' }}
                @endunless
                @if ($editing)
                    · {{ count($pairs) }} {{ $this->enquiryOnly ? 'consignor & consignee '.\Illuminate\Support\Str::plural('block', count($pairs)) : \Illuminate\Support\Str::plural('record', count($pairs)) }} under {{ $this->orderNumber }}
                    @if ($lockedCount > 0) · {{ $lockedCount }} locked @endif
                @else
                    · {{ $viewOnly ? ($viewInfo['status'] ?? 'Accepted') : ($isQuote ? 'Pending confirmation until Create order' : 'Customer confirmation: Not requested') }}
                    · {{ $multiOrder ? count($pageOrders).' orders, '.collect($pageOrders)->sum(fn ($o) => $o['summary']['records'] ?? 0).' records' : count($pairs).' '.\Illuminate\Support\Str::plural('record', count($pairs)).' under one order number' }}
                @endif
            </div>
            {{-- every button of the page under the form (client, 17 Nov 2026: the page is scrolled to its end anyway; they were
                 at the top right since 16 Nov): Add another order, Cancel, Save, and Confirm, pay & print, beside the price summary --}}
            <div class="ow-actions ow-head-actions">
                @if ($this->canAddOrder())
                    <button type="button" wire:click="addOrder" class="ow-btn" title="Another customer's order on this page; each order keeps its own colour and is created with the same Save">+ Add another order</button>
                @endif
                {{-- a saved quotation: what was changed on it before (user, 16 Nov 2026) --}}
                @if ($isQuote && filled($this->quoteId ?? null))
                    <button type="button" wire:click="mountAction('history')" class="ow-btn" title="The fields changed on this quotation before: from which value to which value">History</button>
                @endif
                @if ($viewOnly)
                    <a href="{{ $copy['cancel_url'] }}" class="ow-btn">Back to quotations</a>
                @else
                <a href="{{ $copy['cancel_url'] }}" class="ow-btn">Cancel</a>
                @php
                    $payNow = $this->paysAny();
                    $submit = match (true) {
                        $editing => $copy['submit'],
                        $multiOrder => 'Save '.count($pageOrders).' orders'.($payNow ? ' & record payment' : '').' →',
                        $payNow => 'Save order & record payment →',
                        default => $copy['submit'],
                    };
                @endphp
                @php
                    // the records the window asks about: those without the lorry and transfer code fields of their own
                    $assignRows = [];
                    if (! $editing && ! $isQuote) {
                        foreach ($this->orders as $aoi => $aorder) {
                            foreach (array_values($aorder['pairs'] ?? []) as $ai => $apair) {
                                if ($this->csnRows($apair) === []) {
                                    $assignRows[] = ['oi' => $aoi, 'i' => $ai, 'label' => (count($this->orders) > 1 ? 'Order '.($aoi + 1).' · ' : '').'Record '.($ai + 1),
                                        'name' => trim((string) ($apair['consignee_name'] ?? ''))];
                                }
                            }
                        }
                    }
                @endphp
                <button type="button" @if ($editing || $isQuote || $assignRows === []) wire:click="save" @else x-data x-on:click="$dispatch('og-assign-open', { then: 'save' })" @endif wire:loading.attr="disabled" class="ow-btn ow-btn-primary">{{ $submit }}</button>
                @endif
                @if (! $editing && ! $isQuote)
                    {{-- the customer at the counter with the goods (client, 1 Nov 2026): one click confirms, records the Cash
                         payment, issues the Cash Bill and creates the CSN, then opens both to print --}}
                    {{-- the CSN opens in a new tab, ready to check and print (user, 10 Nov 2026): the tab is opened on the click
                         itself (a tab opened later is blocked as a pop-up) and moved to the CSN PDF once the order is saved;
                         it closes when nothing was created (a check failed, or the CSN waits for the goods) --}}
                    {{-- every click ends the tab (user, 11 Nov 2026): the CSN PDF's address comes back from saveAndPrint (and as an
                         event) and the tab shows it; with no CSN — a check failed, the order was refused, a Customer Drop Off
                         waits for the goods, the request failed — the tab closes. The order page is told which PDF is open
                         already (sessionStorage), so it does not load it a second time --}}
                    <button type="button"
                            x-data="{
                                tab: null,
                                done(url) {
                                    const tab = this.tab;
                                    this.tab = null;
                                    if (! tab || tab.closed) { return }
                                    if (url) {
                                        try { sessionStorage.setItem('og-print-opened', url) } catch (e) {}
                                        tab.location.replace(url);
                                    } else {
                                        tab.close();
                                    }
                                },
                                go() {
                                    if (this.tab && ! this.tab.closed) { return }
                                    this.tab = window.open('', '_blank');
                                    if (this.tab) { this.tab.document.write('<title>Preparing the documents…</title><p style=&quot;font:16px system-ui,sans-serif;padding:2rem;color:#334155&quot;>Saving the order and preparing the documents to print…</p>'); }
                                    $wire.saveAndPrint().then((url) => this.done(url || null)).catch(() => this.done(null));
                                },
                            }"
                            x-init="void Livewire.hook('request', ({ fail }) => fail(() => done(null)))"
                            x-on:click="go()"
                            x-on:og-assign-print.window="go()"
                            x-on:og-print-tab.window="done($event.detail.url)"
                            x-on:og-print-tab-cancel.window="done(null)"
                            wire:loading.attr="disabled" wire:target="saveAndPrint" class="ow-btn ow-btn-primary" title="Save and confirm the order now: Cash is paid, Term and COD pay nothing here. One PDF opens in a new tab to print: Cash Bill + CSN (Cash), Proforma + CSN (COD), the CSN twice (Credit / Term)">Confirm, pay &amp; print →</button>
                @endif
            </div>
        </div>
    </div>
    {{-- on create (user, 10 Dec 2026): a window asks for the lorry and the transfer code of each record, both optional -
         a short cut, they can still be set on the CSN afterwards. It was the field "Assign lorry (optional)" of every
         record. "Save order" opens it; "Confirm, pay & print" saves and prints straight away, without the window
         (client, 18 Dec 2026: the lorry is assigned from the CSN) --}}
    @if (! $editing && ! $isQuote)
        @php
            $assignCodes = \App\Filament\Resources\ConsignmentNoteResource::transferCodeOptions();
            $assignRows = $assignRows ?? [];
        @endphp
        <div x-data="{ open: false, then: 'save',
                       run() { this.open = false; if (this.then === 'print') { $dispatch('og-assign-print') } else { $wire.save() } } }"
             x-on:og-assign-open.window="then = $event.detail.then; open = true"
             x-on:keydown.escape.window="open = false">
            <div x-show="open" x-cloak class="ow-file-viewer" x-on:click.self="open = false" role="dialog" aria-modal="true" aria-label="Assign lorry and transfer code">
                <div class="ow-file-viewer-box" style="width:min(40rem,100%);overflow:visible">
                    <div class="ow-file-viewer-head">
                        <span class="ow-file-viewer-name">Assign lorry and transfer code</span>
                        <button type="button" class="ow-btn" style="margin-left:auto" x-on:click="open = false">Close</button>
                    </div>
                    <div style="padding:.9rem;overflow:auto;max-height:calc(100vh - 12rem)">
                        <div class="ow-note" style="margin-bottom:.7rem">Optional. Leave both empty to assign later on the CSN.</div>
                        {{-- each record is set by itself (the first assigned, the second left for later). From the second
                             record on, "Same as above" takes the transfer code and lorry chosen for the record above it
                             (user, 15 Dec 2026) --}}
                        @foreach ($assignRows as $rn => $row)
                            @php
                                $above = $assignRows[$rn - 1] ?? null;
                                $mine = 'orders.'.$row['oi'].'.pairs.'.$row['i'];
                                $theirs = $above ? 'orders.'.$above['oi'].'.pairs.'.$above['i'] : null;
                            @endphp
                            <div wire:key="assign-{{ $row['oi'] }}-{{ $row['i'] }}" style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem;margin-bottom:.7rem">
                                <div style="grid-column:1 / -1;font-weight:600;display:flex;align-items:center;gap:.5rem">
                                    <span>{{ $row['label'] }}@if ($row['name'] !== '') <span class="ow-note">· {{ $row['name'] }}</span>@endif</span>
                                    @if ($above)
                                        <button type="button" class="ow-btn" style="margin-left:auto;padding:.15rem .55rem;font-size:.72rem"
                                                x-on:click="$wire.set('{{ $mine }}.transfer_code', $wire.get('{{ $theirs }}.transfer_code') ?? '', false); $wire.set('{{ $mine }}.lorry_id', $wire.get('{{ $theirs }}.lorry_id') ?? '', false)">Same as above</button>
                                    @endif
                                </div>
                                <div class="ow-field">
                                    <label for="assign-code-{{ $row['oi'] }}-{{ $row['i'] }}">Transfer code</label>
                                    <select id="assign-code-{{ $row['oi'] }}-{{ $row['i'] }}" wire:model="orders.{{ $row['oi'] }}.pairs.{{ $row['i'] }}.transfer_code" class="ow-select">
                                        <option value="">— None —</option>
                                        @foreach ($assignCodes as $code => $label)
                                            <option value="{{ $code }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="ow-field">
                                    <label for="assign-lorry-{{ $row['oi'] }}-{{ $row['i'] }}">Lorry</label>
                                    <select id="assign-lorry-{{ $row['oi'] }}-{{ $row['i'] }}" wire:model="orders.{{ $row['oi'] }}.pairs.{{ $row['i'] }}.lorry_id" class="ow-select">
                                        <option value="">— Assign later —</option>
                                        @foreach ($assignLorries as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div style="display:flex;justify-content:flex-end;gap:.5rem;padding:.7rem .9rem;border-top:1px solid var(--ow-line, #e5e7eb)">
                        <button type="button" class="ow-btn" x-on:click="open = false">Back</button>
                        <button type="button" class="ow-btn ow-btn-primary" x-on:click="run()">Continue</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
    {{-- photo viewer: a product photo / saved file opens here (same viewer as the payment slips) --}}
    <div x-data="{ view: null }"
         x-on:og-file-view.window="view = $event.detail"
         x-on:keydown.escape.window="view = null">
        <template x-teleport="body">
            <div x-show="view" x-cloak x-transition.opacity class="ow-file-viewer" x-on:click.self="view = null" role="dialog" aria-modal="true" aria-label="Photo">
                <div class="ow-file-viewer-box" x-show="view">
                    <div class="ow-file-viewer-head">
                        <span class="ow-file-viewer-name" x-text="view?.name"></span>
                        <a x-bind:href="view?.url" target="_blank" rel="noopener" class="ow-file-viewer-link">Open in new tab</a>
                        <button type="button" class="ow-file-viewer-close" x-on:click="view = null" aria-label="Close">&times;</button>
                    </div>
                    <div class="ow-file-viewer-body">
                        <template x-if="view && view.image"><img x-bind:src="view.url" x-bind:alt="view.name"></template>
                        <template x-if="view && ! view.image"><iframe x-bind:src="view.url" x-bind:title="view.name"></iframe></template>
                    </div>
                </div>
            </div>
        </template>
    </div>
    <script>
        (() => {
            if (window.ogOrderPhotoViewerReady) return;
            window.ogOrderPhotoViewerReady = true;

            // a row of the Amount summary opens its order: scroll to its "1. Customer & ownership"
            window.addEventListener('og-order-opened', (event) => setTimeout(() => {
                document.getElementById('ow-order-section1-' + (event.detail?.order ?? 0))?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }, 120));

            // a field failed the check (user, 19 Nov 2026): scroll to the first one marked in red and put the cursor in it
            window.addEventListener('og-order-invalid', () => setTimeout(() => {
                const error = [...document.querySelectorAll('.ow-page .ow-field-error')].find((el) => el.offsetParent !== null);
                if (! error) return;
                error.scrollIntoView({ behavior: 'smooth', block: 'center' });
                const box = error.parentElement?.querySelector('.ow-input, .ow-select, .ow-textarea') ?? error.previousElementSibling?.querySelector?.('.ow-input, .ow-select, .ow-textarea');
                if (box && ! box.disabled && box.tagName !== 'SELECT') box.focus({ preventScroll: true });
            }, 350));

            // Enter in a box goes to the next field, as Tab does (client, 26 Nov 2026); not in a multi-line box (a new
            // line), a search box of a dropdown, or a button (it still clicks)
            document.addEventListener('keydown', (event) => {
                const el = event.target;
                if (event.key !== 'Enter' || event.shiftKey || event.ctrlKey || event.altKey || event.isComposing) return;
                if (! el.closest?.('.ow-page') || el.tagName !== 'INPUT' || el.closest('.og-ss-panel, [role="listbox"], .choices')) return;
                if (['checkbox', 'radio', 'button', 'submit', 'file'].includes(el.type)) return;
                event.preventDefault();
                const fields = [...document.querySelectorAll('.ow-page input, .ow-page select, .ow-page textarea, .ow-page button, .ow-page [tabindex]:not([tabindex="-1"])')]
                    .filter((f) => ! f.disabled && f.tabIndex >= 0 && f.type !== 'hidden' && f.offsetParent !== null && ! f.closest('[inert], .og-ss-panel'));
                const next = fields[fields.indexOf(el) + 1];
                if (next) { next.focus(); if (next.select && next.tagName === 'INPUT') next.select(); }
            });

            const open = (tile) => window.dispatchEvent(new CustomEvent('og-file-view', { detail: {
                url: tile.dataset.url,
                name: tile.dataset.name || '',
                image: tile.dataset.image === '1',
            } }));

            // a photo tile (product row / saved files) opens the viewer instead of a new tab
            document.addEventListener('click', (event) => {
                const tile = event.target.closest('[data-og-view]');
                if (! tile || event.target.closest('button') || event.ctrlKey || event.metaKey || event.shiftKey) return;
                event.preventDefault();
                open(tile);
            });
            document.addEventListener('keydown', (event) => {
                const tile = event.target.closest?.('span[data-og-view]');
                if (tile && (event.key === 'Enter' || event.key === ' ')) {
                    event.preventDefault();
                    open(tile);
                }
            });
        })();
    </script>
</x-filament-panels::page>
