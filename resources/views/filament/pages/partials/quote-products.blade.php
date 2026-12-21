{{-- Create quotation, section 2 (client, 1 Dec 2026): the pickups on top - a row each, with its optional extra
     charges - then a card per drop-off location; in the card its price rows (one per drop-off type: quantity from /
     to, price, drop-off minimum) of its own; a product has no drop-off location of its own. The quotation is kept as one row per product and drop-off type (pricing, Accept by
     customer and the PDF read it), each picked up at the first pickup; the pickups are kept apart (form.pickups).
     The first row of a card carries the card's fields, the first row of a product its product fields
     (CreateQuotation::syncGroups copies them to the other rows). --}}
@php
    $limitLabels = \App\Filament\Resources\UomResource::LIMITS;
    $decimalOnly = "\$el.value = \$el.value.replace(/[^0-9.]/g, '').replace(/(\\..*)\\./g, '\$1')";
    $tree = $this->quoteTree($pairs);
    $productCount = array_sum(array_map(fn ($card) => count($card['products']), $tree));
    $allTypes = $this->dropOffTypeOptions();
    $pickups = array_values((array) ($form['pickups'] ?? [])) ?: [['location_id' => '', 'extra_charge' => '']];
@endphp
<style>
    .ow-page .ow-q-pickup { border: 1px solid rgb(100 116 139 / .75); border-radius: .5rem; overflow: hidden; }
    .ow-page .ow-q-pickup + .ow-q-pickup { margin-top: .9rem; }
    .ow-page .ow-q-pickups { display: grid; gap: .45rem; margin-bottom: .9rem; }
    .ow-page .ow-q-notes { display: grid; gap: .35rem; margin-top: .8rem; font-size: .85rem; }
    .ow-page .ow-q-part { margin-top: .6rem; }
    .ow-page .ow-q-part-line { border-top: 1px solid rgb(203 213 225); margin-top: 1rem; padding-top: .8rem; }
    .dark .ow-page .ow-q-part-line { border-top-color: rgb(71 85 105); }
    .ow-page .ow-q-part-title { font-weight: 700; font-size: .8rem; text-transform: uppercase; letter-spacing: .04em; margin-bottom: .4rem; }
    .ow-page .ow-q-note-edit { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .4rem 1.2rem; }
    .ow-page .ow-q-pickup-line { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .6rem .9rem; }
    .ow-page .ow-q-pickup-line .ow-q-product-title { align-self: center; font-size: .85rem; min-width: 5rem; }
    .ow-page .ow-q-pickup-line .ow-dim { min-width: 12rem; }
    .ow-page .ow-q-pickup-line .ow-actions { align-self: center; }
    .ow-page .ow-q-pickup-bar { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .6rem .9rem; padding: .5rem .7rem; background: rgb(226 232 240); border-bottom: 1px solid rgb(100 116 139 / .5); }
    .dark .ow-page .ow-q-pickup-bar { background: rgb(30 41 59); }
    .ow-page .ow-q-pickup-bar .ow-q-product-title { align-self: center; font-size: .85rem; min-width: 5rem; }
    .ow-page .ow-q-pickup-bar .ow-dim { min-width: 12rem; }
    .ow-page .ow-q-pickup-bar .ow-actions { margin-left: auto; align-self: center; }
    .ow-page .ow-q-pickup-body { padding: .6rem .7rem; display: grid; gap: .6rem; }
    .ow-page .ow-q-block { display: grid; gap: .5rem; border-top: 1px solid rgb(148 163 184 / .55); padding-top: .55rem; }
    .ow-page .ow-q-products-title { font-weight: 600; font-size: .8rem; margin-top: .2rem; }
    .ow-page .ow-q-pick-row { display: flex; flex-wrap: wrap; gap: .5rem; align-items: flex-start; }
    .ow-page .ow-q-pick-row > .ow-dim:first-child { flex: 1 1 30rem; min-width: 0; grid-template-columns: minmax(0, 1fr); }
    /* the type and the sub-category wide enough to read (user, 30 Nov 2026); the product takes the rest */
    .ow-page .ow-q-pick-row .ow-product-pick { grid-template-columns: 11.5rem minmax(12rem, 1fr); }
    .ow-page .ow-q-pick-row .ow-product-pick:has(> :nth-child(3)) { grid-template-columns: 11.5rem 13rem minmax(12rem, 1fr); }
    .ow-page .ow-q-pick-row > .ow-q-size { flex: 0 0 9.5rem; }
    .ow-page .ow-q-pick-row > .ow-q-weight { flex: 0 0 7rem; }
    .ow-page .ow-q-pick-row > label.ow-dim:not(.ow-q-weight) { flex: 0 1 15rem; min-width: 10rem; }
    .ow-page .ow-q-row-actions { display: flex; gap: .35rem; align-items: center; padding-top: 1.05rem; }
    .ow-page .ow-q-rows { width: 100%; }
    /* a box per drop-off type, side by side (user, 2 Dec 2026) */
    .ow-page .ow-q-types { display: grid; grid-template-columns: repeat(auto-fill, minmax(21rem, 1fr)); gap: .6rem; align-items: start; }
    .ow-page .ow-q-typebox { border: 1px solid rgb(148 163 184 / .7); border-radius: .45rem; padding: .5rem .6rem; background: rgb(248 250 252); display: grid; gap: .35rem; }
    .dark .ow-page .ow-q-typebox { background: rgb(17 24 39 / .45); }
    .ow-page .ow-q-typebox-head { display: flex; align-items: flex-end; gap: .4rem; }
    .ow-page .ow-q-typebox .ow-q-rows th:first-child, .ow-page .ow-q-typebox .ow-q-rows td:first-child { width: auto; }
    .ow-page .ow-q-typebox .ow-q-rows .ow-input { min-width: 0; }
    .ow-page .ow-q-rows th:first-child, .ow-page .ow-q-rows td:first-child { padding-left: 0; width: 13rem; }
    .ow-page .ow-q-rows td:last-child { width: 2.2rem; }
    .ow-page .ow-q-rows .ow-input { width: 100%; min-width: 6rem; }
    .ow-page .ow-q-same-type { display: block; padding-left: .7rem; font-size: .75rem; }
    @media (max-width: 720px) { .ow-page .ow-q-pick-row .ow-product-pick, .ow-page .ow-q-pick-row .ow-product-pick:has(> :nth-child(3)) { grid-template-columns: minmax(0, 1fr); } }
</style>
<div class="ow-card ow-card-pad" @if ($this->isViewOnly()) inert @endif>
    <div class="ow-card-title">2. Products</div>
    {{-- the pickups of the quotation (client, 1 Dec 2026): a row each with its optional extra charges; the drop-off
         cards under them hold the prices and the products --}}
    <div class="ow-q-pickups">
        @foreach ($pickups as $pn => $pickup)
            <div class="ow-q-pickup-line" wire:key="ow-q{{ $oi }}-pickup-{{ $pn }}">
                <span class="ow-q-product-title">Pickup {{ $pn + 1 }}</span>
                <label class="ow-dim">
                    <span>Pickup location</span>
                    <select wire:model.live="orders.{{ $oi }}.form.pickups.{{ $pn }}.location_id" class="ow-select" aria-label="Pickup location {{ $pn + 1 }}">
                        <option value="">— Select —</option>
                        @foreach ($locations as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ow-dim">
                    <span title="Optional. Added to the pick-up minimum of this pickup location: together they are its charge in section 3 and on the quotation PDF">Extra charges (RM) · optional</span>
                    <input type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.600ms="orders.{{ $oi }}.form.pickups.{{ $pn }}.extra_charge" class="ow-input" placeholder="None" aria-label="Extra charges of pickup {{ $pn + 1 }}" x-on:input="{{ $decimalOnly }}">
                    @error($ep.'form.pickups.'.$pn.'.extra_charge')<div class="ow-field-error">{{ $message }}</div>@enderror
                </label>
                @if (count($pickups) > 1)
                    <span class="ow-actions">
                        <button type="button" wire:click="inOrder({{ $oi }}, 'removePickup', {{ $pn }})" class="ow-icon-btn" title="Remove this pickup location" aria-label="Remove pickup {{ $pn + 1 }}">✕</button>
                    </span>
                @endif
            </div>
        @endforeach
        <div><button type="button" wire:click="inOrder({{ $oi }}, 'addPickup')" class="ow-btn-link">+ Add pickup location</button></div>
    </div>
    @foreach ($tree as $pn => $card)
        @php
            $pl = $card['lead'];
            $prow = "orders.{$oi}.pairs.{$pl}";
        @endphp
        <div class="ow-q-pickup" wire:key="ow-q{{ $oi }}-dropoff-{{ $pairs[$pl]['pickup_group'] ?? $pn }}-{{ $pl }}">
            <div class="ow-q-pickup-bar">
                <span class="ow-q-product-title">Drop off {{ $pn + 1 }}</span>
                <label class="ow-dim">
                    <span>Drop-off location <span class="ow-req">*</span></span>
                    <select wire:model.live="{{ $prow }}.to_location_id" class="ow-select" aria-label="Drop-off location {{ $pn + 1 }}">
                        <option value="">— Select —</option>
                        @foreach ($locations as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                        {{-- a place that is not an area yet, e.g. a consignee's own place with its own price (client,
                             18 Dec 2026): Others, then its name; it is kept as an area (Master Data > Area) --}}
                        <option value="other">Others</option>
                    </select>
                    @if (($pairs[$pl]['to_location_id'] ?? '') === 'other')
                        {{-- typed, not chosen (user, 16 Dec 2026): who the price is for and where, so the place says which consignee /
                             consignor and location it means - kept as the area "ABC SDN BHD - NILAI" --}}
                        <span style="display:flex;flex-wrap:wrap;gap:.35rem;margin-top:.3rem;align-items:center" x-data="{ party: '', place: '', get name() { return [this.party.trim(), this.place.trim()].filter(Boolean).join(' - ') } }">
                            <input type="text" x-model="party" maxlength="90" class="ow-input" style="flex:1 1 11rem" placeholder="Consignee / consignor name" aria-label="Consignee or consignor of drop-off {{ $pn + 1 }}" x-init="$nextTick(() => $el.focus())" x-on:keydown.enter.prevent="name && $wire.otherLocation({{ $oi }}, {{ $pl }}, name)">
                            <input type="text" x-model="place" maxlength="55" class="ow-input" style="flex:1 1 8rem" placeholder="Location (e.g. Nilai)" aria-label="Location of drop-off {{ $pn + 1 }}" x-on:keydown.enter.prevent="name && $wire.otherLocation({{ $oi }}, {{ $pl }}, name)">
                            <button type="button" class="ow-btn-link" x-on:click="name && $wire.otherLocation({{ $oi }}, {{ $pl }}, name)">Add</button>
                            <span class="ow-note" style="flex:1 1 100%" x-show="name" x-text="'Will show as: ' + name"></span>
                        </span>
                    @endif
                    @error($ep.'pairs.'.$pl.'.to_location_id')<div class="ow-field-error">{{ $message }}</div>@enderror
                </label>
                {{-- the minimum charge of this drop-off location (client, 6 Dec 2026: beside the location, one per
                     location; it was one box for the whole quotation in section 3); empty = none --}}
                <label class="ow-dim">
                    <span>Drop-off minimum (RM)</span>
                    <input type="text" inputmode="decimal" autocomplete="off" style="width:9rem" wire:model.live.debounce.600ms="{{ $prow }}.drop_off_min" class="ow-input" placeholder="{{ ! empty($pairs[$pl]['drop_off_min_mixed']) ? 'As keyed per row' : 'None' }}" aria-label="Drop-off minimum of drop-off {{ $pn + 1 }}" x-on:input="{{ $decimalOnly }}">
                    @error($ep.'pairs.'.$pl.'.drop_off_min')<div class="ow-field-error">{{ $message }}</div>@enderror
                </label>
                {{-- Duplicate the whole card to another drop-off location (user, 1 Dec 2026), asked in a window --}}
                <span class="ow-actions">
                    <button type="button" wire:click="mountAction('duplicateDropOff', { order: {{ $oi }}, pair: {{ $pl }} })" class="ow-btn ow-btn-sm" title="Copy this drop-off, its products and prices, to another drop-off location">Duplicate</button>
                </span>
                @if (count($tree) > 1)
                    <span class="ow-actions" style="margin-left:0">
                        <button type="button" wire:click="inOrder({{ $oi }}, 'removeDropOff', {{ $pl }})" wire:confirm="Remove this drop-off location and its products?" class="ow-icon-btn" title="Remove this drop-off location and its products" aria-label="Remove drop off {{ $pn + 1 }}">✕</button>
                    </span>
                @endif
            </div>
            <div class="ow-q-pickup-body">
                <div class="ow-q-products-title">Products <span class="ow-muted">· choose the product, then its price for each drop-off type</span></div>
                @foreach ($card['products'] as $qn => $product)
                    @php
                        $i = $product['lead'];
                        $pair = $pairs[$i];
                        $item = $pair['items'][0] ?? [];
                        $kind = $this->itemKind($item);
                        $new = $this->isNewProduct($item);
                        $row = "orders.{$oi}.pairs.{$i}";
                        $field = "{$row}.items.0";
                    @endphp
                    {{-- the key carries the row number: the fields are bound to it, and must be bound again when a row added or
                         removed above moves the product (else they write to the old row number) --}}
                    {{-- a product of the card: a row of its own (no box, no price rows: the card's are its prices), a line
                         between two products --}}
                    <div class="ow-q-block" wire:key="ow-q{{ $oi }}-product-{{ $pair['product_group'] ?? $i }}-{{ $i }}">
                        @php $columns = $this->specialColumns($item); @endphp
                            <div class="ow-q-pick-row">
                                <div class="ow-dim">
                                    <span>Product {{ $qn + 1 }} <span class="ow-req">*</span></span>
                                    <div class="ow-product-pick">
                                        <select wire:model.live="{{ $field }}.kind" class="ow-select" aria-label="Product type">
                                            <option value="">— Type —</option>
                                            @foreach ($productKinds as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        @if ($kind === 'measurement')
                                            <select wire:model.live="{{ $field }}.sub_category" class="ow-select" aria-label="Sub-category">
                                                <option value="">— Sub-category —</option>
                                                @foreach ($measurementOptions as $value => $label)
                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                @endforeach
                                                <option value="__new__">+ New product / size band…</option>
                                            </select>
                                            {{-- the sizes the product has in Master Data → Measurements, as on Create order (client,
                                                 1 Dec 2026): choosing one fills L, W, H (its range) and the weight, which can be edited --}}
                                            @php $sizeGroups = $new ? [] : $this->sizeBandGroups((string) ($item['sub_category'] ?? '')); $sizeBands = array_merge(...array_map('array_values', array_values($sizeGroups)) ?: [[]]); @endphp
                                            @if ($sizeBands !== [])
                                                <select wire:model.live="{{ $field }}.size_band" class="ow-select" aria-label="Size" title="Choose one of this product's sizes: its L, W, H and weight are filled in and can be edited">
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
                                        @elseif ($kind !== '')
                                            {{-- type, then sub-category, then the product of that sub-category (user, 25 Oct 2026) --}}
                                            @php $sub = (string) ($item['sub_category'] ?? ''); @endphp
                                            <select wire:model.live="{{ $field }}.sub_category" class="ow-select" aria-label="Sub-category">
                                                <option value="">— Sub-category —</option>
                                                {{-- the option's value is the sub-category's NAME (user, 25 Nov 2026) --}}
                                                @foreach ($this->subCategoryOptions($kind) as $label)
                                                    <option value="{{ $label }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            <select wire:model.live="{{ $field }}.catalog_key" class="ow-select" aria-label="Product">
                                                <option value="">{{ $sub === '' ? 'Choose the sub-category first' : '— Select '.($kind === 'lorry' ? 'lorry' : 'item').' —' }}</option>
                                                @if ($sub !== '')
                                                    @foreach ($this->kindProductOptions($kind, $sub) as $key => $label)
                                                        <option value="{{ $key }}">{{ $label }}</option>
                                                    @endforeach
                                                @endif
                                                <option value="new">+ New {{ $kind === 'lorry' ? 'lorry' : 'item' }}…</option>
                                            </select>
                                        @else
                                            <select class="ow-select" disabled aria-label="Product"><option>Choose the type first</option></select>
                                        @endif
                                    </div>
                                    @if ($kind === 'measurement' && ! $new && $this->measurementNote($item) !== '')
                                        <div class="ow-price-hint">{{ $this->measurementNote($item) }}</div>
                                    @elseif ($new && filled($item['item_name'] ?? null))
                                        <div class="ow-price-hint">New product: {{ $item['item_name'] }}</div>
                                    @endif
                                    @error($ep.'pairs.'.$i.'.items.0.item_name')<div class="ow-field-error">{{ $message }}</div>@enderror
                                </div>
                                {{-- the goods' size and weight on the product's own row (user, 30 Nov 2026: no second row); optional --}}
                                @if ($kind !== '' && ! $new)
                                @if ($kind === 'measurement')
                                    {{-- L, W, H as min – max ranges (user, 28 Oct 2026): the size bands are ranges too --}}
                                    @foreach (['length' => 'L (cm)', 'width' => 'W (cm)', 'height' => 'H (cm)'] as $dim => $dimLabel)
                                        <div class="ow-dim ow-q-size">
                                            <span>{{ $dimLabel }}</span>
                                            <div class="ow-dim-range">
                                                <input type="text" inputmode="decimal" autocomplete="off" placeholder="Min" aria-label="{{ $dimLabel }} min" wire:model.live.debounce.600ms="{{ $field }}.{{ $dim }}" class="ow-input" x-on:input="{{ $decimalOnly }}">
                                                <span aria-hidden="true">–</span>
                                                <input type="text" inputmode="decimal" autocomplete="off" placeholder="Max" aria-label="{{ $dimLabel }} max" wire:model.live.debounce.600ms="{{ $field }}.{{ $dim }}_max" class="ow-input" x-on:input="{{ $decimalOnly }}">
                                            </div>
                                        </div>
                                    @endforeach
                                @endif
                                <label class="ow-dim ow-q-weight">
                                    <span>Weight (kg)</span>
                                    <input type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.600ms="{{ $field }}.weight" class="ow-input" x-on:input="{{ $decimalOnly }}">
                                </label>
                                @endif
                                {{-- no drop-off location on a product (client, 1 Dec 2026): it is the card's --}}
                                <div class="ow-q-row-actions">
                                <span class="ow-actions">
                                    @if ($productCount > 1)
                                        <button type="button" wire:click="inOrder({{ $oi }}, 'removeQuoteProduct', {{ $i }})" class="ow-icon-btn" title="Remove this product" aria-label="Remove this product">✕</button>
                                    @endif
                                </span>
                                </div>
                            </div>
                            @if ($kind !== '')
                                @if ($new)
                                    @once
                                        <style>
                                            .ow-combo { position: relative; }
                                            .ow-combo-list { position: absolute; z-index: 30; top: 100%; left: 0; min-width: 100%; max-height: 16rem; overflow-y: auto; margin-top: .2rem; padding: .25rem; background: #fff; border: 1px solid rgb(209 213 219); border-radius: .5rem; box-shadow: 0 8px 24px rgb(0 0 0 / .12); }
                                            .ow-combo-list button { display: block; width: 100%; text-align: left; padding: .4rem .6rem; border-radius: .35rem; font-size: .875rem; white-space: nowrap; }
                                            .ow-combo-list button:hover, .ow-combo-list button.on { background: rgb(243 244 246); }
                                            .dark .ow-combo-list { background: rgb(17 24 39); border-color: rgb(55 65 81); }
                                            .dark .ow-combo-list button:hover, .dark .ow-combo-list button.on { background: rgb(31 41 55); }
                                        </style>
                                    @endonce
                                    <div class="ow-special-title">New {{ $kind === 'lorry' ? 'chartered lorry' : 'product' }} · added to the {{ $productKinds[$kind] ?? '' }} products when the customer accepts</div>
                                    <div class="ow-special-grid">
                                        @if ($columns['sub_category'])
                                            {{-- a search box over the sub-categories (user, 9 Dec 2026): type to search, pick one, or keep
                                                 what is typed as a new sub-category. It starts at the sub-category chosen above. --}}
                                            <div class="ow-dim ow-combo" wire:key="ow-q{{ $oi }}-newsub-{{ $i }}-{{ $kind }}"
                                                x-data="{ open: false, typed: false, q: @js((string) ($item['product']['sub_category'] ?? '')), options: @js($this->subCategoryOptions($kind)),
                                                    get shown() { const s = (this.q || '').toLowerCase().trim(); return this.options.filter(o => ! this.typed || s === '' || o.toLowerCase().includes(s)); },
                                                    save() { if (this.q !== this.sent) { this.sent = this.q; $wire.set('{{ $field }}.product.sub_category', this.q); } }, sent: @js((string) ($item['product']['sub_category'] ?? '')),
                                                    pick(o) { this.q = o; this.open = false; this.typed = false; this.save(); } }"
                                                x-on:click.outside="if (open) { open = false; save(); }" x-on:keydown.escape="open = false">
                                                <span>Sub-category</span>
                                                <input type="text" autocomplete="off" x-model="q" x-on:focus="open = true; typed = false" x-on:input="open = true; typed = true" x-on:keydown.enter.prevent="if (shown.length === 1) { pick(shown[0]) } else { open = false; save() }" x-on:keydown.tab="open = false; save()" class="ow-input" placeholder="Search or type a new one" role="combobox" aria-label="Sub-category" x-bind:aria-expanded="open">
                                                <div class="ow-combo-list" x-show="open && shown.length" x-cloak>
                                                    <template x-for="o in shown" :key="o">
                                                        <button type="button" x-on:click="pick(o)" x-text="o" x-bind:class="o === q ? 'on' : ''"></button>
                                                    </template>
                                                </div>
                                            </div>
                                        @endif
                                        <label class="ow-dim">
                                            <span>{{ $kind === 'lorry' ? 'Lorry size' : 'Item' }} <span class="ow-req">*</span></span>
                                            <input type="text" autocomplete="off" wire:model.blur="{{ $field }}.product.base_item" class="ow-input" placeholder="{{ $kind === 'lorry' ? 'e.g. 10 FT Lorry' : 'Leave blank to use the sub-category' }}">
                                        </label>
                                        @foreach ($columns['limits'] as $limit)
                                            <label class="ow-dim">
                                                <span>{{ $limitLabels[$limit] }}</span>
                                                <input type="text" inputmode="decimal" autocomplete="off" wire:model.blur="{{ $field }}.product.{{ $limit }}" class="ow-input" x-on:input="{{ $decimalOnly }}">
                                            </label>
                                        @endforeach
                                    </div>
                                    @foreach (collect($errors->keys())->filter(fn ($k) => str_starts_with($k, $ep.'pairs.'.$i.'.items.0.product.')) as $errorKey)
                                        <div class="ow-field-error">{{ $errors->first($errorKey) }}</div>
                                    @endforeach
                                @endif
                            @endif
                {{-- the product's prices (user, 2 Dec 2026): a box per drop-off type, side by side - "Default: 1 to 5 = 10,
                     6 to 10 = 20 …" beside "Shopping Centre: …". A box has its quantity rows (+ Add row, up to five) and a
                     Duplicate: the same rows again for the next drop-off type, to change the type and the prices only --}}
                <div class="ow-q-types">
                    @foreach ($product['types'] as $t)
                        @php
                            $typeRow = "orders.{$oi}.pairs.{$t}";
                            $typeField = "{$typeRow}.items.0";
                            $special = $pairs[$t]['items'][0]['special'] ?? [];
                            // the rows shown: those filled, and those opened with + Add row
                            $lastFilled = 1;
                            foreach (\App\Support\UomPriceRows::RANGES as $n => $letter) {
                                if (filled($special["range_{$letter}_from"] ?? null) || filled($special["range_{$letter}_to"] ?? null) || filled($special["range_{$letter}_price"] ?? null)) {
                                    $lastFilled = $n + 1;
                                }
                            }
                            $shown = min(count(\App\Support\UomPriceRows::RANGES), max($lastFilled, (int) ($pairs[$t]['items'][0]['ranges_shown'] ?? 1)));
                            $typeLabel = $allTypes[($pairs[$t]['drop_off_type'] ?? '') ?: 'default'] ?? '';
                            // a product priced by weight: the price keyed in is a rate, per kg or per ton (client, 16 Dec 2026)
                            $byWeight = \App\Domains\MasterData\Models\Uom::query()->where('name', $pairs[$t]['items'][0]['item_name'] ?? '')->first(['priced_per_kg', 'priced_per_ton']);
                            $rateUnit = $byWeight?->priced_per_kg ? ($byWeight->priced_per_ton ? 'ton' : 'kg') : null;
                            $moreTypes = count($product['types']) < count($allTypes);
                            // a product whose minimum is per piece (a cable drum): the least one piece costs is keyed in
                            // here, per drop-off type; empty = the price list's, shown grey (client, 21 Dec 2026)
                            $perPiece = $this->perPieceProduct($pairs[$t]) !== null;
                            $perPieceDefault = $perPiece ? $this->perPieceDefault($pairs[$t]) : null;
                        @endphp
                        <div class="ow-q-typebox" wire:key="ow-q{{ $oi }}-type-{{ $pair['product_group'] ?? $i }}-{{ $t }}">
                            <div class="ow-q-typebox-head">
                                <label class="ow-dim" style="flex:1 1 auto;min-width:0">
                                    <span>Drop-off type</span>
                                    <select wire:model.live="{{ $typeRow }}.drop_off_type" class="ow-select" aria-label="Drop-off type">
                                        @foreach ($this->dropOffTypesFor($pairs, $t) as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                        {{-- a type that is not on the list yet (user, 17 Dec 2026): last in the list, in grey; it
                                             opens a small window for its name and minimum charge (newDropOffTypeAction) --}}
                                        <option value="__new" data-og-add>+ New drop-off type</option>
                                    </select>
                                </label>
                                @if ($moreTypes)
                                    <button type="button" wire:click="inOrder({{ $oi }}, 'duplicateDropOffType', {{ $t }})" class="ow-btn ow-btn-sm" title="The same quantity rows again for another drop-off type: change the type and the prices">Duplicate</button>
                                @endif
                                @if (count($product['types']) > 1)
                                    <button type="button" wire:click="inOrder({{ $oi }}, 'removeDropOffType', {{ $t }})" class="ow-icon-btn" title="Remove this drop-off type" aria-label="Remove this drop-off type">✕</button>
                                @endif
                            </div>
                            <table class="ow-ranges ow-q-rows">
                                <thead>
                                    <tr>
                                        <th>Qty from</th>
                                        <th>Qty to</th>
                                        <th @if ($rateUnit) title="This product is priced by weight: key in the rate per {{ $rateUnit }}. An order's price is its weight × this rate." @endif>Price (RM{{ $rateUnit ? ' per '.$rateUnit : '' }})</th>
                                        @if ($perPiece)
                                            <th title="The least ONE piece costs. An order charges weight × rate, or this minimum, whichever is higher, for each piece. Empty = the price list's minimum.">Minimum per piece (RM)</th>
                                        @endif
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach (array_slice(\App\Support\UomPriceRows::RANGES, 0, $shown) as $rn => $letter)
                                        <tr wire:key="ow-q{{ $oi }}-range-{{ $pair['product_group'] ?? $i }}-{{ $t }}-{{ $letter }}">
                                            <td><input type="text" inputmode="decimal" autocomplete="off" aria-label="Quantity from" wire:model.live.debounce.600ms="{{ $typeField }}.special.range_{{ $letter }}_from" class="ow-input" x-on:input="{{ $decimalOnly }}"></td>
                                            <td><input type="text" inputmode="decimal" autocomplete="off" aria-label="Quantity to" wire:model.live.debounce.600ms="{{ $typeField }}.special.range_{{ $letter }}_to" class="ow-input" placeholder="and above" x-on:input="{{ $decimalOnly }}"></td>
                                            <td><input type="text" inputmode="decimal" autocomplete="off" aria-label="Price for this range" wire:model.live.debounce.600ms="{{ $typeField }}.special.range_{{ $letter }}_price" class="ow-input" x-on:input="{{ $decimalOnly }}"></td>
                                            @if ($perPiece && $rn === 0)
                                                <td rowspan="{{ $shown }}" style="vertical-align:top"><input type="text" inputmode="decimal" autocomplete="off" aria-label="Minimum per piece" wire:model.live.debounce.600ms="{{ $typeRow }}.per_piece_min" class="ow-input" placeholder="{{ $perPieceDefault !== null ? number_format($perPieceDefault, 2) : 'None' }}" x-on:input="{{ $decimalOnly }}"></td>
                                            @endif
                                            <td>
                                                @if ($rn === $shown - 1 && $shown > 1)
                                                    <button type="button" wire:click="inOrder({{ $oi }}, 'removeRange', {{ $t }})" class="ow-icon-btn" title="Remove this quantity row" aria-label="Remove this quantity row">✕</button>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            @if ($shown < count(\App\Support\UomPriceRows::RANGES))
                                <div><button type="button" wire:click="inOrder({{ $oi }}, 'showRange', {{ $t }})" class="ow-btn-link">+ Add row</button></div>
                            @endif
                            @foreach (collect($errors->keys())->filter(fn ($k) => str_starts_with($k, $ep.'pairs.'.$t.'.items.0.special.')) as $errorKey)
                                <div class="ow-field-error">{{ $typeLabel }}: {{ $errors->first($errorKey) }}</div>
                            @endforeach
                        </div>
                    @endforeach
                </div>
                @if (count($product['types']) < count($allTypes))
                    <div><button type="button" wire:click="inOrder({{ $oi }}, 'addDropOffType', {{ $i }})" class="ow-btn-link">+ Add drop-off type</button></div>
                @endif
                    </div>
                @endforeach
                <div><button type="button" wire:click="inOrder({{ $oi }}, 'addQuoteProduct', {{ $pl }})" class="ow-btn-link">+ Add product</button></div>
            </div>
        </div>
    @endforeach
    <div style="margin-top:.7rem">
        <button type="button" wire:click="inOrder({{ $oi }}, 'addDropOff')" class="ow-btn ow-btn-sm">+ Add drop-off location</button>
    </div>
    @foreach ($productKinds as $kindValue => $kindLabel)
        <datalist id="ow-sub-{{ $kindValue }}">
            @foreach ($this->subCategoryOptions($kindValue) as $sub)
                <option value="{{ $sub }}"></option>
            @endforeach
        </datalist>
    @endforeach
</div>

{{-- 3. Additional charges (client, 1 Dec 2026). On top the default charges to fill in: the pick-up minimum and the
     construction site minimum (empty = the price list's, shown grey). Under them the result, nothing to type: what
     section 2 gives - a line per pickup (pick-up minimum + its extra charges), a line per drop-off minimum keyed in
     on a price row ("Drop off Air Hitam · Shopping Centre 30.00") - and the notes the PDF prints at its bottom. --}}
@php
    $extraLines = $this->extraChargeLines($pairs, $pickups, $form['pickup_min_charge'] ?? null);
    $dropOffLines = $this->dropOffMinimumLines($pairs);
    $quoteNotes = $this->quoteNotes($pairs, $form);
@endphp
<div class="ow-card ow-card-pad" @if ($this->isViewOnly()) inert @endif>
    <div class="ow-card-title">3. Additional charges</div>
    <div class="ow-q-products-title">Default charges <span class="ow-muted">· fill in to change; empty = the default shown; tick the construction site minimum to print it below</span></div>
    <div class="ow-q-note-edit">
        <label class="ow-dim">
            <span>Pick-up minimum (RM)</span>
            <input type="text" inputmode="decimal" autocomplete="off" style="width:10rem" wire:model.live.debounce.600ms="orders.{{ $oi }}.form.pickup_min_charge" class="ow-input" placeholder="{{ number_format($quoteNotes['pickup_default'], 2, '.', '') }}" aria-label="Pick-up minimum" x-on:input="{{ $decimalOnly }}">
            @error($ep.'form.pickup_min_charge')<div class="ow-field-error">{{ $message }}</div>@enderror
        </label>
        {{-- a site minimum box for each drop-off type chosen in section 2 (user, 8 Dec 2026): Construction Site its
             own, any other type (Hospital, Hotel...) the minimum of its rows; empty = the drop-off location's --}}
        {{-- only when a Construction Site drop-off type is chosen in section 2 (user, 10 Dec 2026: it was always shown
             for a few hours that day); its tick decides whether the line is printed under the quotation --}}
        @if ($this->usesConstructionSite($pairs))
            <label class="ow-dim">
                <span><input type="checkbox" wire:model.live="orders.{{ $oi }}.form.site_min_note.construction" title="Print this minimum under the quotation" aria-label="Print the construction site minimum under the quotation" style="margin-right:.3rem;vertical-align:middle">Construction site minimum (RM)</span>
                <input type="text" inputmode="decimal" autocomplete="off" style="width:10rem" wire:model.live.debounce.600ms="orders.{{ $oi }}.form.construction_min_charge" class="ow-input" placeholder="{{ number_format($quoteNotes['construction_default'], 2, '.', '') }}" aria-label="Construction site minimum" x-on:input="{{ $decimalOnly }}">
                @error($ep.'form.construction_min_charge')<div class="ow-field-error">{{ $message }}</div>@enderror
            </label>
        @endif
        @foreach ($this->dropOffMinimumTypes($pairs) as $typeKey => $typeLabel)
            <label class="ow-dim" wire:key="ow-q{{ $oi }}-type-min-{{ $typeKey }}">
                {{-- no tick: only the construction site minimum has one (user, 9 Dec 2026); this one prints when filled --}}
                <span>{{ $typeLabel }} site minimum (RM)</span>
                <input type="text" inputmode="decimal" autocomplete="off" style="width:10rem" wire:model.live.debounce.600ms="orders.{{ $oi }}.form.drop_off_type_min.{{ $typeKey }}" class="ow-input" placeholder="{{ ($typeDefault = \App\Domains\MasterData\Models\DropOffMinCharge::amountFor($typeKey)) > 0 ? number_format($typeDefault, 2, '.', '') : 'None' }}" aria-label="{{ $typeLabel }} site minimum" x-on:input="{{ $decimalOnly }}">
                @error($ep.'form.drop_off_type_min.'.$typeKey)<div class="ow-field-error">{{ $message }}</div>@enderror
            </label>
        @endforeach
    </div>

    {{-- the result in two parts with a line between (user, 8 Dec 2026): pickup on top, drop off under it, each with
         its lines and its notes; the surcharge note is of the whole quotation --}}
    <div class="ow-q-products-title" style="margin-top:1rem">Result <span class="ow-muted">· from section 2 and the defaults above, as printed on the quotation</span></div>
    <div class="ow-q-part">
        <div class="ow-q-part-title">Pickup</div>
        @if ($extraLines !== [])
            <div class="ow-table-wrap">
                <table class="ow-price-table">
                    <thead>
                        <tr>
                            <th>Charge</th>
                            <th class="ow-num">Minimum (RM)</th>
                            <th class="ow-num">Extra charges (RM)</th>
                            <th class="ow-num">Total (RM)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($extraLines as $line)
                            <tr>
                                <td>{{ $line['label'] }} <span class="ow-muted">ADD(+) · per service</span></td>
                                <td class="ow-num">{{ number_format($line['minimum'], 2) }}</td>
                                <td class="ow-num">{{ number_format($line['extra'], 2) }}</td>
                                <td class="ow-num"><strong>{{ number_format($line['amount'], 2) }}</strong></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="ow-muted" style="margin:0">No pickup location yet.</p>
        @endif
        <div class="ow-q-notes">
            <div>* {{ $quoteNotes['lines'][0] }}</div>
        </div>
    </div>
    <div class="ow-q-part ow-q-part-line">
        <div class="ow-q-part-title">Drop off</div>
        @if ($dropOffLines !== [])
            <div class="ow-table-wrap">
                <table class="ow-price-table">
                    <thead>
                        <tr>
                            <th>Charge</th>
                            <th class="ow-num">Minimum (RM)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($dropOffLines as $line)
                            <tr>
                                <td>{{ $line['label'] }} <span class="ow-muted">· drop-off minimum</span></td>
                                <td class="ow-num"><strong>{{ number_format($line['amount'], 2) }}</strong></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @elseif (count($quoteNotes['lines']) < 2)
            <p class="ow-muted" style="margin:0">No drop-off minimum.</p>
        @endif
        @if (count($quoteNotes['lines']) > 1)
            <div class="ow-q-notes">
                @foreach (array_slice($quoteNotes['lines'], 1) as $noteLine)
                    <div>* {{ $noteLine }}</div>
                @endforeach
            </div>
        @endif
    </div>
    <div class="ow-q-notes ow-q-part-line" style="padding-top:.8rem">
        <div>* {{ $quoteNotes['surcharge'] }}</div>
    </div>
</div>
