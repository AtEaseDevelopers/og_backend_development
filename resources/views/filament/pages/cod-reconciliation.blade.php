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
        <div style="margin-top:.35rem">When the lorries come back, press <strong>Scan COD hand-in</strong>, scan each CSN and key in the money each lorry hands in.</div>
        <div style="margin-top:.35rem">Tick several lines and use <strong>Verify selected</strong> when the amounts are exactly as the drivers recorded.</div>
    </div>

    @php
        $rm = fn ($v) => 'RM '.number_format((float) $v, 2);
        $handIns = $this->handIns();
        $tenant = \Filament\Facades\Filament::getTenant();
    @endphp
    <style>
        .cod-tabs { display:flex; gap:.4rem; flex-wrap:wrap; }
        .cod-tab { padding:.4rem .9rem; border-radius:.5rem; border:1px solid rgba(128,128,128,.35); font-size:.85rem; font-weight:600; background:transparent; color:inherit; opacity:.7; cursor:pointer; }
        .cod-tab.on { opacity:1; background:rgba(128,128,128,.16); border-color:rgba(128,128,128,.6); }
        .cod-card { border:1px solid rgba(128,128,128,.25); border-radius:.75rem; overflow:hidden; }
        .cod-table { width:100%; border-collapse:collapse; font-size:.85rem; }
        .cod-table th { text-align:left; font-size:.68rem; text-transform:uppercase; letter-spacing:.05em; opacity:.7; padding:.5rem .6rem; border-bottom:1px solid rgba(128,128,128,.3); }
        .cod-table td { padding:.5rem .6rem; border-bottom:1px solid rgba(128,128,128,.18); vertical-align:top; }
        .cod-sub { display:block; font-size:.75rem; opacity:.7; }
        .cod-num { text-align:right; white-space:nowrap; }
        .cod-pill { display:inline-block; font-size:.72rem; font-weight:700; padding:.05rem .45rem; border-radius:.4rem; }
        .cod-ok { background:rgba(22,163,74,.16); color:#16a34a; }
        .cod-short { background:rgba(220,38,38,.16); color:#dc2626; }
        .cod-inner { background:rgba(128,128,128,.09); }
        .cod-input { width:100%; border:1px solid rgba(128,128,128,.45); border-radius:.5rem; padding:.4rem .6rem; background:transparent; color:inherit; font-size:.9rem; }
        select.cod-input { appearance:auto; background-image:none; padding-right:.6rem; }
        .cod-input option { color:#111827; }
        .cod-filter { display:flex; gap:.5rem; align-items:center; flex-wrap:wrap; font-size:.85rem; margin:.6rem 0; }
        .cod-filter .cod-input { width:auto; }
        .cod-lorry { border:1px solid rgba(128,128,128,.3); border-radius:.75rem; padding:.7rem .8rem; margin-top:.7rem; }
        .cod-lorry-head { display:flex; gap:.8rem; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; }
        .cod-lorry-head > div { min-width:9rem; }
        .cod-link { color:rgb(var(--primary-600)); font-weight:600; }
    </style>

    {{-- two tabs (user, 19 Dec 2026, layout B): the lorry hand-ins, a row opens its CSNs; and every COD line --}}
    <div x-data="{ tab: 'lorries' }">
        <div class="cod-tabs">
            <button type="button" class="cod-tab" :class="tab === 'lorries' && 'on'" x-on:click="tab = 'lorries'">Lorry hand-ins ({{ $handIns->count() }})</button>
            <button type="button" class="cod-tab" :class="tab === 'lines' && 'on'" x-on:click="tab = 'lines'">CSN lines</button>
        </div>

        <div x-show="tab === 'lorries'">
            <div class="cod-filter">
                <span>Hand-in date</span>
                <input type="date" class="cod-input" wire:model.live="handInFrom">
                <span>to</span>
                <input type="date" class="cod-input" wire:model.live="handInUntil">
            </div>
            <div class="cod-card">
                <table class="cod-table">
                    <thead>
                        <tr><th style="width:2rem"></th><th>Lorry / driver</th><th>CSNs</th><th class="cod-num">Due</th><th class="cod-num">Received</th><th>Voucher</th><th></th></tr>
                    </thead>
                    @forelse ($handIns as $handIn)
                        <tbody x-data="{ open: false }" wire:key="hand-in-{{ $handIn->id }}">
                            <tr style="cursor:pointer" x-on:click="open = ! open">
                                <td><span x-text="open ? '▾' : '▸'"></span></td>
                                <td>
                                    {{ $handIn->lorry_no }}
                                    <span class="cod-sub">{{ collect([$handIn->driver?->name, $handIn->lorry_company])->filter()->implode(' · ') ?: '—' }}</span>
                                    <span class="cod-sub">{{ $handIn->created_at?->format('d/m/Y H:i') }} · {{ $handIn->receiver?->name ?? '—' }}</span>
                                </td>
                                <td>{{ $handIn->csn_count }}</td>
                                <td class="cod-num">{{ $rm($handIn->expected_amount) }}</td>
                                <td class="cod-num">
                                    {{ $rm($handIn->received_amount) }}
                                    <span class="cod-sub">{{ $handIn->methodLabel() }}</span>
                                    <span class="cod-sub" style="opacity:1">
                                        @if ((float) $handIn->shortage_amount > 0)
                                            <span class="cod-pill cod-short">Short {{ $rm($handIn->shortage_amount) }}</span>
                                        @else
                                            <span class="cod-pill cod-ok">Full</span>
                                        @endif
                                    </span>
                                </td>
                                <td>
                                    @if ($handIn->paymentVoucher)
                                        <a class="cod-link" target="_blank" x-on:click.stop href="{{ route('filament.admin.payment-vouchers.pdf', ['tenant' => $tenant, 'paymentVoucher' => $handIn->paymentVoucher->id]) }}">{{ $handIn->paymentVoucher->number }}</a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td><a class="cod-link" target="_blank" x-on:click.stop href="{{ route('filament.admin.cod-hand-ins.pdf', ['tenant' => $tenant, 'session' => $handIn->session_code]) }}">PDF</a></td>
                            </tr>
                            <tr x-show="open" x-cloak class="cod-inner">
                                <td></td>
                                <td colspan="6">
                                    <table class="cod-table">
                                        @foreach ($handIn->payments as $payment)
                                            <tr>
                                                <td>{{ $payment->consignmentNote?->number ?? '—' }}</td>
                                                <td>{{ $payment->customer?->company_name ?? '—' }}</td>
                                                <td class="cod-num">{{ $rm((float) $payment->amount + (float) $payment->shortage_amount) }}</td>
                                            </tr>
                                        @endforeach
                                        @if (filled($handIn->remarks))<tr><td colspan="3">Remarks: {{ $handIn->remarks }}</td></tr>@endif
                                    </table>
                                </td>
                            </tr>
                        </tbody>
                    @empty
                        <tbody><tr><td colspan="7" style="text-align:center;opacity:.7;padding:1.5rem">No lorry hand-in on these dates</td></tr></tbody>
                    @endforelse
                </table>
            </div>
        </div>

        <div x-show="tab === 'lines'" x-cloak style="margin-top:.6rem">
            {{ $this->table }}
        </div>
    </div>

    {{-- the scan window (client, via user 19 Dec 2026): scan each CSN, grouped by lorry, the money a lorry --}}
    <x-filament::modal id="cod-hand-in" width="6xl" :close-by-clicking-away="false">
        <x-slot name="heading">{{ $this->handInPdf ? 'COD Reconciliation PDF' : 'Scan COD hand-in' }}</x-slot>

        @if ($this->handInPdf)
            <iframe src="{{ $this->handInPdf }}" title="COD Reconciliation PDF" style="width:100%;height:70vh;border:1px solid rgba(128,128,128,.3);border-radius:.5rem;background:#fff"></iframe>
        @else
            @php $groups = $this->handInGroups(); $drivers = $this->handInDrivers(); @endphp
            <div>
                <label style="font-size:.85rem;font-weight:600">Scan CSN</label>
                <input type="text" class="cod-input" style="margin-top:.25rem;font-size:1rem" placeholder="KL261200275" autocomplete="off"
                    wire:model="scanInput" wire:keydown.enter.prevent="scanCsn" x-data x-init="$nextTick(() => $el.focus())"
                    x-on:open-modal.window="if ($event.detail.id === 'cod-hand-in') setTimeout(() => $el.focus(), 150)">
                @if ($this->scanError)
                    <div style="margin-top:.4rem;color:#dc2626;font-size:.85rem;font-weight:600">{{ $this->scanError }}</div>
                @endif
            </div>

            @foreach ($groups as $key => $group)
                <div class="cod-lorry" wire:key="scan-lorry-{{ $key }}">
                    <div class="cod-lorry-head">
                        <div>
                            <strong>{{ $group['lorry_no'] }}</strong>
                            <span class="cod-sub">{{ $group['lorry_company'] ?: '—' }} · {{ count($group['rows']) }} CSN{{ count($group['rows']) > 1 ? 's' : '' }}</span>
                        </div>
                        <div>
                            <span class="cod-sub">Driver</span>
                            <select class="cod-input" wire:model.live="lorryInput.{{ $key }}.driver_id">
                                <option value="">Choose</option>
                                @foreach ($drivers as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <span class="cod-sub">Should hand in</span>
                            <strong>{{ $rm($group['due']) }}</strong>
                        </div>
                        {{-- cash or bank in, for the Daily COD Closing report (client, 22 Dec 2026) --}}
                        <div>
                            <span class="cod-sub">Paid by</span>
                            <select class="cod-input" wire:model.live="lorryInput.{{ $key }}.method">
                                @foreach (\App\Domains\Billing\Models\CodHandIn::METHODS as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <span class="cod-sub">Money received (RM)</span>
                            <input type="number" step="0.01" min="0" class="cod-input" wire:model.live.debounce.400ms="lorryInput.{{ $key }}.received">
                        </div>
                    </div>
                    @if ($group['over'] > 0)
                        <div style="margin-top:.4rem;color:#dc2626;font-size:.85rem;font-weight:600">{{ $rm($group['over']) }} more than this lorry should hand in. Check the amount.</div>
                    @elseif ($group['short'] > 0)
                        <div style="margin-top:.4rem;color:#dc2626;font-size:.85rem;font-weight:600">Short {{ $rm($group['short']) }} · a Payment Voucher of {{ $rm($group['short']) }} is made for the driver on save.</div>
                    @elseif ($group['received'] !== null)
                        <div style="margin-top:.4rem;font-size:.85rem;font-weight:600;color:#16a34a">Full amount.</div>
                    @endif
                    <table class="cod-table" style="margin-top:.4rem">
                        @foreach ($group['rows'] as $row)
                            <tr wire:key="scan-{{ $row['csn_id'] }}">
                                <td>{{ $row['number'] }}@unless ($row['delivered'])<span class="cod-sub">Not marked delivered yet: marked on save</span>@endunless</td>
                                <td>{{ $row['customer'] ?: '—' }}</td>
                                <td class="cod-num">{{ $rm($row['due']) }}</td>
                                <td style="width:2rem;text-align:right"><button type="button" title="Remove" wire:click="removeScan({{ $row['csn_id'] }})" style="color:#dc2626;font-weight:700">✕</button></td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            @endforeach

            @if ($groups !== [])
                <div style="display:flex;gap:1rem;flex-wrap:wrap;justify-content:space-between;margin-top:.8rem;font-size:.9rem;font-weight:600">
                    <span>{{ count($groups) }} lorr{{ count($groups) > 1 ? 'ies' : 'y' }} · {{ count($this->scanned) }} CSN{{ count($this->scanned) > 1 ? 's' : '' }}</span>
                    <span>Should hand in {{ $rm(collect($groups)->sum('due')) }}</span>
                    <span>Received {{ $rm(collect($groups)->sum(fn ($g) => (float) $g['received'])) }}</span>
                    <span>Short {{ $rm(collect($groups)->sum('short')) }}</span>
                </div>
                <div style="margin-top:.6rem">
                    <label style="font-size:.85rem;font-weight:600">Remarks</label>
                    <input type="text" class="cod-input" style="margin-top:.25rem" wire:model="handInRemarks">
                </div>
            @endif
        @endif

        <x-slot name="footer">
            <div style="display:flex;gap:.5rem;justify-content:flex-end;flex-wrap:wrap;width:100%">
                <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'cod-hand-in' })">Close</x-filament::button>
                @if ($this->handInPdf)
                    <x-filament::button color="gray" tag="a" :href="$this->handInPdf" target="_blank">Open in new tab</x-filament::button>
                    <x-filament::button wire:click="openHandIn">Scan another hand-in</x-filament::button>
                @else
                    <x-filament::button wire:click="saveHandIn" wire:loading.attr="disabled" :disabled="$this->scanned === []">Save hand-in</x-filament::button>
                @endif
            </div>
        </x-slot>
    </x-filament::modal>
</x-filament-panels::page>
