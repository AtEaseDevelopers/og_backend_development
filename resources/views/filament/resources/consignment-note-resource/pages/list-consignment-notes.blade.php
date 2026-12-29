@php
    $stripDays = $this->stripDays();
    $hasCsnDate = filled($csnFrom) || filled($csnTo);
@endphp

<x-filament-panels::page
    @class([
        'fi-resource-list-records-page',
        'fi-resource-' . str_replace('/', '-', $this->getResource()::getSlug()),
    ])
>
    {{-- CSN list only: filter card fields on phones, the column toggle in the table header row and the CSN date strip. The ow-* classes come from order-workspace-theme. --}}
    <style>
        .csn-list { display: grid; gap: .75rem; grid-template-columns: minmax(0, 1fr); }
        /* the order's payment term beside the CSN number, styled as the tag of Order management (user, 30 Nov 2026); the table is outside .csn-list */
        .fi-resource-consignment-notes .csn-ctype { display: inline-block; margin-left: .3rem; padding: 0 .35rem; border-radius: .25rem; border: 1px solid; font-size: .62rem; font-weight: 700; line-height: 1.5; letter-spacing: .03em; text-transform: uppercase; white-space: nowrap; vertical-align: middle; }
        .fi-resource-consignment-notes .csn-ctype-cash { background: #f0fdf4; color: #15803d; border-color: #bbf7d0; }
        .fi-resource-consignment-notes .csn-ctype-code { background: #f5f3ff; color: #6d28d9; border-color: #ddd6fe; }
        /* transferred from / to another company (client, 8 Dec 2026) */
        .fi-resource-consignment-notes .csn-ctype-moved { background: #ecfeff; color: #0e7490; border-color: #a5f3fc; }
        .dark .fi-resource-consignment-notes .csn-ctype-moved { background: rgb(14 116 144 / .3); color: #67e8f9; border-color: rgb(34 211 238 / .35); }
        /* the Branch column: as narrow as its tag (client, 8 Dec 2026: less to scroll sideways) */
        .fi-resource-consignment-notes .fi-ta-table td.fi-table-cell-sa-prefix, .fi-resource-consignment-notes .fi-ta-table th.fi-table-header-cell-sa-prefix { width: 1%; white-space: nowrap; }
        .fi-resource-consignment-notes .fi-ta-table td.fi-table-cell-sa-prefix .fi-ta-text { padding-left: .5rem; padding-right: .25rem; }
        .fi-resource-consignment-notes .fi-ta-table th.fi-table-header-cell-sa-prefix { padding-left: .5rem; padding-right: .25rem; }
        .dark .fi-resource-consignment-notes .csn-ctype-code { background: rgb(91 33 182 / .3); color: #c4b5fd; border-color: rgb(139 92 246 / .35); }
        .fi-resource-consignment-notes .csn-ctype-cod { background: #fffbeb; color: #b45309; border-color: #fde68a; }
        .fi-resource-consignment-notes .csn-ctype-term { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
        .dark .fi-resource-consignment-notes .csn-ctype-cash { background: rgb(22 101 52 / .3); color: #86efac; border-color: rgb(34 197 94 / .35); }
        .dark .fi-resource-consignment-notes .csn-ctype-cod { background: rgb(146 64 14 / .25); color: #fcd34d; border-color: rgb(245 158 11 / .35); }
        .dark .fi-resource-consignment-notes .csn-ctype-term { background: rgb(30 64 175 / .25); color: #93c5fd; border-color: rgb(59 130 246 / .35); }
        /* one filter row: the fields share the width (search a bit wider), Filters + / Reset at the end */
        .csn-list .ow-filter-top > .ow-field { flex: 0 0 15.5rem; min-width: 0; }
        .csn-list .ow-filter-top > .ow-field.ow-search { flex: 0 1 20rem; max-width: none; }
        /* the buttons of the rows ticked on ONE line that is always there (client, 30 Dec 2026: they came on two
           lines with "2 records selected" as a third, and pushed the table down at every tick): the bulk buttons at
           the left, "n records selected · Select all · Deselect all" at the right of the same line. The subsheets'
           own button is not shown here - the bar at the foot of the screen has it (Assign to lorry) */
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta > .fi-ta-ctn { position: relative; }
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-ctn > .fi-ta-header-ctn { display: flex !important; align-items: center; min-height: 3.75rem; border: 0; }
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-header-ctn > .fi-ta-header { display: none !important; }
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-header-ctn > .fi-ta-header-toolbar { display: flex !important; flex: 1 1 auto; padding-top: .4rem; padding-bottom: .4rem; border: 0; }
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-header-toolbar .fi-ta-actions { flex-wrap: wrap; justify-content: flex-start; gap: .4rem; }
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-header-toolbar .fi-btn { padding: .35rem .7rem; }
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-ctn > .fi-ta-selection-indicator { position: absolute; top: 0; right: .5rem; height: 3.75rem; flex-direction: row; align-items: center; gap: .75rem; padding: 0 .25rem; background: transparent !important; border: 0; white-space: nowrap; }
        @media (max-width: 1100px) {
            .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-ctn > .fi-ta-selection-indicator { position: static; height: auto; padding: .35rem .75rem; }
        }
        /* a slimmer filter card (client, 30 Dec 2026): the boxes as wide as they need, not the whole screen */
        .csn-list .ow-filter-top { justify-content: flex-start; }
        .csn-list .ow-filter-top .ow-actions { margin-left: 0; }
        @media (max-width: 639px) {
            .csn-list .ow-filter-top > .ow-field { flex: 1 1 100%; max-width: none; }
            .csn-list .ow-filter-top .ow-actions { margin-left: 0; }
        }

        /* the column toggle sits in the last header cell (shared: public/js/og/excel-filter.js) */
        /* the CSN theme clips the table card; scroll sideways instead (the CSN no. column stays fixed, see datatable-theme) */
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta > .fi-ta-ctn > .fi-ta-content { overflow-x: auto; overflow-y: hidden; }

        /* "CSN returned" and "Payment status" headers on two lines (narrower columns); the room goes to the CSN number column */
        .fi-resource-consignment-notes .fi-table-header-cell-return-status > [role="button"],
        .fi-resource-consignment-notes .fi-table-header-cell-payment-status > [role="button"] { white-space: normal; }
        .fi-resource-consignment-notes .fi-table-header-cell-return-status .fi-ta-header-cell-label,
        .fi-resource-consignment-notes .fi-table-header-cell-payment-status .fi-ta-header-cell-label { display: block; flex: none; max-width: 5.6rem; white-space: normal; line-height: 1.3; }
        /* as wide as the CSN no. and its subsheet lines need, no more (user, 26 Nov 2026: it left a wide gap) */
        .fi-resource-consignment-notes td.fi-table-cell-number, .fi-resource-consignment-notes th.fi-table-header-cell-number { width: 1%; min-width: 0; white-space: nowrap; }
        .fi-resource-consignment-notes td.fi-table-cell-number .ow-sub-line { white-space: nowrap; }
        /* the list fits the screen, no left-right scrolling (client, 27 Nov 2026): tighter cells, the Items column
           wide enough for "1 PALLET · ITEM", the notes under the number may wrap */
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-table td .fi-ta-text,
        .fi-resource-consignment-notes.fi-resource-list-records-page .fi-ta-table th.fi-ta-header-cell { padding-left: .5rem; padding-right: .5rem; }
        .fi-resource-consignment-notes td.fi-table-cell-items-summary { min-width: 9rem; max-width: 16rem; }
        /* a smaller list, less to scroll sideways (client, 8 Dec 2026): less space left and right of every cell; a
           long status ("Pending lorry assignment") takes two lines */
        .fi-resource-consignment-notes .fi-ta-table td .fi-ta-text { padding-left: .5rem; padding-right: .5rem; }
        .fi-resource-consignment-notes .fi-ta-table th.fi-ta-header-cell { padding-left: .5rem; padding-right: .5rem; }
        .fi-resource-consignment-notes td.fi-table-cell-status .fi-badge, .fi-resource-consignment-notes td.fi-table-cell-delivery-status .fi-badge { max-width: 7.5rem; white-space: normal; text-align: left; line-height: 1.25; }
        .fi-resource-consignment-notes td.fi-table-cell-status .fi-badge .truncate, .fi-resource-consignment-notes td.fi-table-cell-delivery-status .fi-badge .truncate { white-space: normal; overflow: visible; }
        .fi-resource-consignment-notes td.fi-table-cell-number .fi-ta-text-item + p, .fi-resource-consignment-notes td.fi-table-cell-number p { white-space: normal; max-width: 15rem; }

        /* CSN returned / Payment status: the header on two rows, so the column is narrow (user, 14 Dec 2026) */
        .fi-resource-consignment-notes th.fi-table-header-cell-store-return-status .fi-ta-header-cell-label,
        .fi-resource-consignment-notes th.fi-table-header-cell-return-status .fi-ta-header-cell-label,
        .fi-resource-consignment-notes th.fi-table-header-cell-store-payment-status .fi-ta-header-cell-label,
        .fi-resource-consignment-notes th.fi-table-header-cell-payment-status .fi-ta-header-cell-label { display: inline-block; width: min-content; white-space: normal; text-align: left; line-height: 1.15; }

        /* lorry plate with a lorry icon (the CSN's lorry, each subsheet's) */
        .ow-lorry-plate { display: inline-flex; align-items: center; gap: .2rem; font-weight: 600; white-space: nowrap; }
        .ow-lorry-icon { width: .95rem; height: .95rem; flex: none; }

        /* Status / Service / Moved toggles in one wrapping row, each with its caption above it */
        .csn-toggles { display: flex; flex-wrap: wrap; justify-content: flex-start; align-items: flex-end; gap: .75rem 1rem; } /* left-aligned (user, 4 Nov 2026) */
        .csn-toggle-field { display: flex; flex-direction: column; gap: .3rem; min-width: 0; max-width: 100%; }
        .csn-toggle-field nav { margin-left: 0; margin-right: 0; }
        .csn-toggle-caption { padding-left: .35rem; font-size: .75rem; font-weight: 500; color: rgb(100 116 139); }
        .dark .csn-toggle-caption { color: rgb(148 163 184); }
        /* the toggle chosen stands out (user, 26 Nov 2026: a light grey was hard to see): filled blue, white text */
        .csn-toggles .fi-tabs-item.fi-active, .csn-toggles .fi-tabs-item-active { background: rgb(37 99 235) !important; box-shadow: 0 1px 2px rgb(0 0 0 / .15); }
        .csn-toggles .fi-tabs-item.fi-active .fi-tabs-item-label, .csn-toggles .fi-tabs-item-active .fi-tabs-item-label { color: #fff !important; font-weight: 600; }
        .csn-toggles .fi-tabs-item.fi-active .fi-badge, .csn-toggles .fi-tabs-item-active .fi-badge { background: rgb(255 255 255 / .9) !important; color: rgb(30 64 175) !important; }

        /* a CSN's subsheets: one line each under its number (tick = select for Assign to lorry) */
        .ow-sub-lines { display: grid; gap: .2rem; margin-top: .35rem; }
        /* orange: a subsheet, not the CSN itself (blue once ticked) */
        .ow-sub-line { display: flex; flex-wrap: wrap; align-items: center; gap: .3rem; padding: .2rem .35rem; border: 1px dashed rgb(249 115 22); border-radius: .4rem; background: rgb(255 247 237); font-size: .72rem; color: rgb(124 45 18); cursor: default; }
        /* a box that opens 'Assign to a lorry' on a click */
        .ow-sub-line.ow-sub-open { cursor: pointer; }
        .ow-sub-line.ow-sub-open:hover { border-style: solid; background: rgb(255 237 213); }
        .dark .ow-sub-line.ow-sub-open:hover { background: rgb(124 45 18 / .45); }
        /* the floating bar of the rows ticked: Assign to lorry without a scroll to the top */
        .ow-assign-bar { position: fixed; z-index: 25; left: 50%; bottom: 1rem; transform: translateX(-50%); display: flex; align-items: center; gap: .75rem; padding: .55rem .9rem; border-radius: .75rem; background: rgb(17 24 39); color: #fff; font-size: .8rem; box-shadow: 0 10px 25px rgb(0 0 0 / .3); }
        .ow-assign-bar button { border-radius: .5rem; padding: .35rem .8rem; font-weight: 600; }
        .ow-assign-bar .ow-assign-go { background: rgb(249 115 22); color: #fff; }
        .ow-assign-bar .ow-assign-go:hover { background: rgb(234 88 12); }
        .ow-assign-bar .ow-assign-clear { background: transparent; color: rgb(209 213 219); text-decoration: underline; }
        .dark .ow-assign-bar { background: rgb(55 65 81); }
        .dark .ow-sub-line { border-color: rgb(251 146 60 / .7); background: rgb(124 45 18 / .25); color: rgb(254 215 170); }
        .ow-sub-line .ow-sub-arrow { color: rgb(234 88 12); }
        .ow-sub-line .ow-sub-lorry { color: rgb(154 52 18); }
        .dark .ow-sub-line .ow-sub-arrow, .dark .ow-sub-line .ow-sub-lorry { color: rgb(253 186 116); }
        .ow-sub-line:has(.ow-sub-tick:checked) { border-style: solid; border-color: rgb(59 130 246); background: rgb(239 246 255); }
        .dark .ow-sub-line:has(.ow-sub-tick:checked) { background: rgb(30 58 138 / .35); }
        /* tick boxes in one column: the CSN's at the top, level with its number; each subsheet's level with its line
           (moved into the tick-box column; --og-sub-tick-left is measured by the script at the end of the page) */
        .fi-resource-consignment-notes td.fi-ta-selection-cell { vertical-align: top; }
        .ow-sub-line { position: relative; }
        /* a subsheet is one line, so the row is as short as a row without one (client, 30 Dec 2026: the Pick Up rows
           were three and four lines tall); the notes under the number wrap to that width */
        .fi-resource-consignment-notes td.fi-table-cell-number .ow-sub-line { flex-wrap: nowrap; padding: .1rem .35rem; }
        .fi-resource-consignment-notes td.fi-table-cell-number p:has(.ow-sub-lines) { max-width: none; }
        .fi-resource-consignment-notes td.fi-table-cell-number .ow-sub-lines { width: max-content; margin-top: .2rem; }
        .fi-resource-consignment-notes td.fi-table-cell-number .ow-sub-arrow { display: none; }
        .ow-sub-tick { position: absolute; z-index: 3; top: 50%; left: var(--og-sub-tick-left, -41px); width: 1rem; height: 1rem; margin: -.5rem 0 0; cursor: pointer; }
        /* the CSN number column stays fixed right after the tick-box column while scrolling sideways (so the subsheet
           tick boxes stay under the CSN's); the tick-box column is already fixed (datatable-theme) */
        .fi-resource-consignment-notes .fi-ta-table tbody td.fi-table-cell-number,
        .fi-resource-consignment-notes .fi-ta-table thead th.fi-table-header-cell-number { position: sticky; left: var(--og-select-col-w, 44px); z-index: 2; }
        .fi-resource-consignment-notes .fi-ta-table thead th.fi-table-header-cell-number { z-index: 3; }
        .fi-resource-consignment-notes .fi-ta-table tbody td.fi-table-cell-number { background-color: inherit; box-shadow: 1px 0 0 rgb(229 231 235); }
        .dark .fi-resource-consignment-notes .fi-ta-table tbody td.fi-table-cell-number { box-shadow: 1px 0 0 rgb(55 65 81); }
        .fi-resource-consignment-notes .fi-ta-table tbody td.fi-ta-selection-cell { box-shadow: none; }
        .ow-sub-arrow { color: rgb(148 163 184); }
        .ow-sub-no { font-weight: 600; font-variant-numeric: tabular-nums; }
        .ow-sub-lorry { color: rgb(100 116 139); }
        .ow-sub-line .ow-csn-tag { margin: 0; }
        .ow-sub-type-transfer { border-color: rgb(191 219 254) !important; color: rgb(29 78 216) !important; background: rgb(239 246 255) !important; }
        .ow-sub-type-break_bulk { border-color: rgb(254 202 202) !important; color: rgb(185 28 28) !important; background: rgb(254 242 242) !important; }

    </style>

    <div class="flex flex-col gap-y-6">
        {{-- Status toggle, then the Service and Moved toggles beside it; each named by a caption above it --}}
        <div class="csn-toggles">
            <div class="csn-toggle-field">
                <span class="csn-toggle-caption">Status</span>
                <x-filament-panels::resources.tabs />
            </div>

            <div class="csn-toggle-field">
                <span class="csn-toggle-caption">Service</span>
                <x-filament::tabs label="Service">
                    @foreach ($this->serviceToggles() as $toggle)
                        <x-filament::tabs.item
                            :active="(string) $serviceType === $toggle['value']"
                            :badge="$toggle['count']"
                            wire:click="$set('serviceType', '{{ $toggle['value'] }}')"
                        >
                            {{ $toggle['label'] }}
                        </x-filament::tabs.item>
                    @endforeach
                </x-filament::tabs>
            </div>

            <div class="csn-toggle-field">
                <span class="csn-toggle-caption">Branch</span>
                <x-filament::tabs label="Branch">
                    @foreach ($this->branchToggles() as $toggle)
                        <x-filament::tabs.item
                            :active="(string) $saLocation === $toggle['value']"
                            :badge="$toggle['count']"
                            wire:click="$set('saLocation', '{{ $toggle['value'] }}')"
                            :title="$toggle['title']"
                        >
                            {{ $toggle['label'] }}
                        </x-filament::tabs.item>
                    @endforeach
                </x-filament::tabs>
            </div>

            {{-- the Transfer code toggle moved under "Filters +" (user, 3 Nov 2026) --}}

            {{-- the Moved toggle is a select in the filter card, beside Search (user, 3 Nov 2026) --}}
        </div>

        <div class="ow-page csn-list">
            {{-- Filters: same layout as the Orders page --}}
            <div class="ow-card">
                <div class="ow-filters">
                    <div class="ow-filter-top">
                        <div class="ow-field ow-search">
                            <label for="csn-search">Search</label>
                            <input type="search"
                                   id="csn-search"
                                   wire:model.live.debounce.400ms="search"
                                   class="ow-input"
                                   placeholder="Search CSN, customer, DO, order or invoice no.…">
                        </div>
                        {{-- the top row: search and CSN date (everything else behind "Filters +") --}}
                        {{-- CSNs moved to / from another company (user, 28 Oct 2026), as a select beside Search (user, 3 Nov 2026) --}}
                        <div class="ow-field">
                            {{-- "Company transfer" (user, 3 and 4 Nov 2026): a CSN handed to another company to assign a lorry; each choice keeps its count --}}
                            <label>Company transfer</label>
                            <select wire:model.live="moved" class="ow-select">
                                @foreach ($this->movedToggles() as $toggle)
                                    <option value="{{ $toggle['value'] }}" title="{{ $toggle['title'] }}">{{ $toggle['label'] }} ({{ $toggle['count'] }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="ow-field">
                            {{-- the pickup date (client, 18 Nov 2026); the CSN date is under "Filters +" --}}
                            <label>{{ $this->stripLabel() }}</label>
                            <x-og.date-range from="csnFrom" to="csnTo" :from-value="$csnFrom" :to-value="$csnTo" :label="$this->stripLabel()" />
                        </div>
                        <div class="ow-actions">
                            <button type="button" wire:click="toggleFilters" @class(['ow-btn', 'ow-pill-dark' => $filtersOpen])>
                                Filters {{ $filtersOpen ? '−' : '+' }}
                            </button>
                            <button type="button" wire:click="resetFilters" class="ow-btn-link">Reset</button>
                        </div>
                    </div>

                    @if ($filtersOpen)
                        <div class="ow-fgrid">
                            <div class="ow-field">
                                <label>CSN date</label>
                                <x-og.date-range from="issuedFrom" to="issuedTo" :from-value="$issuedFrom" :to-value="$issuedTo" label="CSN date" />
                            </div>
                            {{-- the transfer code first (user, 3 Nov 2026), then customer, order type and payment status: under "Filters +" --}}
                            <div class="ow-field">
                                <label>Transfer code</label>
                                <select wire:model.live="transferCode" class="ow-select">
                                    @foreach ($this->transferCodeOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                            <label>Customer</label>
                            <select wire:model.live="customer" class="ow-select">
                                @foreach ($this->customerOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            </div>
                            <div class="ow-field">
                            <label>Order type</label>
                            <select wire:model.live="orderType" class="ow-select">
                                @foreach ($this->orderTypeOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            </div>
                            <div class="ow-field">
                            <label>Payment status</label>
                            <select wire:model.live="paymentStatus" class="ow-select">
                                @foreach ($this->paymentStatusOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            </div>
                            <div class="ow-field">
                                <label>Billing type</label>
                                <select wire:model.live="billingType" class="ow-select">
                                    @foreach ($this->billingTypeOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                                <label>Branch prefix</label>
                                <select wire:model.live="saLocation" class="ow-select">
                                    @foreach ($this->saLocationOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                                <label>Salesperson</label>
                                <select wire:model.live="salesperson" class="ow-select">
                                    @foreach ($this->salespersonOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="ow-fgrid">
                            <div class="ow-field">
                                <label>Driver</label>
                                <select wire:model.live="driver" class="ow-select">
                                    @foreach ($this->driverOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                                <label>Main lorry</label>
                                <select wire:model.live="lorry" class="ow-select">
                                    @foreach ($this->lorryOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                                <label>Order</label>
                                <select wire:model.live="quotation" class="ow-select">
                                    @foreach ($this->quotationOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                                <label>Claimed</label>
                                <select wire:model.live="claimed" class="ow-select">
                                    @foreach ($this->yesNoOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="ow-fgrid">
                            <div class="ow-field">
                                <label>Assigned to lorry</label>
                                <select wire:model.live="assigned" class="ow-select">
                                    @foreach ($this->yesNoOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                                <label>Has subsheets</label>
                                <select wire:model.live="hasSubsheets" class="ow-select">
                                    @foreach ($this->yesNoOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="ow-field">
                                <label>Amount · Min (MYR)</label>
                                <input type="number" min="0" step="0.01" wire:model.live.debounce.500ms="amountMin" class="ow-input">
                            </div>
                            <div class="ow-field">
                                <label>Amount · Max (MYR)</label>
                                <input type="number" min="0" step="0.01" wire:model.live.debounce.500ms="amountMax" class="ow-input">
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            {{-- CSN date strip: one card per day with its CSN count (other filters and the tab apply); click a day to show only that day --}}
            <section aria-label="{{ $this->stripLabel() }}">
                <div class="ow-strip-head">
                    <span class="ow-strip-title">{{ $this->stripLabel() }} <span class="ow-strip-range">· {{ $this->stripRangeLabel() }}</span></span>
                    <span class="ow-strip-links">
                        @unless ($this->stripShowsToday())
                            <button type="button" wire:click="stripToday" class="ow-btn-link">Today</button>
                        @endunless
                        @if ($hasCsnDate)
                            <button type="button" wire:click="clearCsnDate" class="ow-btn-link">Clear {{ strtolower($this->stripLabel()) === "csn date" ? "CSN date" : "pickup date" }}</button>
                        @endif
                    </span>
                </div>

                <div class="ow-strip">
                    <button type="button" class="ow-strip-nav" wire:click="shiftStrip(-7)" aria-label="Previous 7 days">
                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="M12.5 15l-5-5 5-5" stroke-linecap="round" stroke-linejoin="round" /></svg>
                    </button>

                    <div class="ow-strip-days" role="group" aria-label="Days" wire:loading.attr="aria-busy" wire:target="selectStripDay, shiftStrip, stripToday">
                        @foreach ($stripDays as $day)
                            <button type="button"
                                    wire:key="ow-day-{{ $day['date'] }}"
                                    wire:click="selectStripDay('{{ $day['date'] }}')"
                                    aria-pressed="{{ $day['selected'] ? 'true' : 'false' }}"
                                    @if ($day['today']) title="Today" @endif
                                    @class([
                                        'ow-day',
                                        'is-selected' => $day['selected'],
                                        'is-today' => $day['today'],
                                        'is-empty' => $day['count'] === 0,
                                    ])>
                                <span class="ow-day-date">
                                    @if ($day['today'])
                                        <span class="ow-day-dot" aria-hidden="true"></span><span class="ow-sr">Today,</span>
                                    @endif
                                    {{ $day['label'] }}
                                </span>
                                {{-- written out: Str::plural('CSN') follows the word's case and gives "CSNS" --}}
                                <span class="ow-day-count">{{ $day['count'] === 0 ? 'No CSN' : $day['count'].' CSN'.($day['count'] === 1 ? '' : 's') }}</span>
                            </button>
                        @endforeach
                    </div>

                    <button type="button" class="ow-strip-nav" wire:click="shiftStrip(7)" aria-label="Next 7 days">
                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="M7.5 5l5 5-5 5" stroke-linecap="round" stroke-linejoin="round" /></svg>
                    </button>
                </div>
            </section>
        </div>

        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE, scopes: $this->getRenderHookScopes()) }}

        {{ $this->table }}

        {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER, scopes: $this->getRenderHookScopes()) }}
    </div>
    <script>
        // subsheet tick boxes sit in the table's tick-box column, exactly under the CSN's tick box
        (() => {
            if (window.ogSubTickReady) return;
            window.ogSubTickReady = true;

            const place = () => document.querySelectorAll('.fi-resource-consignment-notes .fi-ta-table').forEach((table) => {
                // the fixed number column starts where the fixed tick-box column ends
                const select = table.querySelector('tbody td.fi-ta-selection-cell');
                if (select?.offsetWidth) table.style.setProperty('--og-select-col-w', select.offsetWidth + 'px');

                const line = table.querySelector('.ow-sub-line');
                const box = line?.closest('tr')?.querySelector('td.fi-ta-selection-cell input[type=checkbox]');
                if (! line || ! box) return;
                const l = line.getBoundingClientRect();
                const b = box.getBoundingClientRect();
                if (! l.width || ! b.width) return;
                table.style.setProperty('--og-sub-tick-left', Math.round(b.left - l.left - (parseFloat(getComputedStyle(line).borderLeftWidth) || 0)) + 'px');
            });
            // measured again once the table has settled: a filter or a column switched on / off changes the widths
            // after the first measure, and the tick boxes were left in the next column (client, 8 Dec 2026)
            const later = () => [0, 150, 600].forEach((ms) => setTimeout(place, ms));
            // the number column sticks while the table scrolls sideways: its distance to the tick-box column changes
            let frame = 0;
            document.addEventListener('scroll', (event) => {
                if (! (event.target instanceof Element) || ! event.target.closest('.fi-resource-consignment-notes')) return;
                cancelAnimationFrame(frame);
                frame = requestAnimationFrame(place);
            }, { capture: true, passive: true });

            document.addEventListener('livewire:initialized', () => {
                Livewire.hook('commit', ({ succeed }) => succeed(later));
                later();
            });
            window.addEventListener('resize', later);
            window.addEventListener('load', later);
            later();
        })();
    </script>

    {{-- the rows ticked (CSNs and / or subsheet boxes): a bar fixed at the foot of the screen with Assign to lorry, so
         there is no scroll back to the top of the list (client, 17 Dec 2026) --}}
    <div
        x-data="{
            csns: 0,
            subs: 0,
            timer: null,
            table() { const el = document.querySelector('.fi-resource-consignment-notes [x-data=table]'); return el ? Alpine.$data(el) : null },
            refresh() { this.csns = (this.table()?.selectedRecords ?? []).length; this.subs = ($wire.selectedSubsheets ?? []).length },
            assign() { this.csns > 0 ? this.table()?.mountBulkAction('bulkAssignLorry') : $wire.mountTableAction('assignSubsheetsToLorry') },
            clear() { this.table()?.deselectAllRecords(); $wire.set('selectedSubsheets', []) },
        }"
        x-init="refresh(); timer = setInterval(() => refresh(), 300)"
        x-show="csns + subs > 0"
        x-cloak
        class="ow-assign-bar"
        wire:ignore.self
    >
        <span x-text="[csns ? csns + ' CSN' + (csns > 1 ? 's' : '') : '', subs ? subs + ' subsheet' + (subs > 1 ? 's' : '') : ''].filter(Boolean).join(' and ') + ' selected'"></span>
        <button type="button" class="ow-assign-go" x-on:click="assign()">Assign to lorry</button>
        <button type="button" class="ow-assign-clear" x-on:click="clear()">Clear</button>
    </div>
</x-filament-panels::page>
