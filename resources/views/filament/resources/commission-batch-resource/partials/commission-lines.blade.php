{{-- Commission lines (one per CSN leg and driver): the system amount and the commission admin may change --}}
{{-- $adjust (the job's page; client, 28 Dec 2026): a tick per row and the Adjustment box above, as on the lorry's page --}}
@php $ticks = $editable && ($adjust ?? false); @endphp
@if ($ticks)
    <style>
        .cms-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; margin-bottom: .6rem; font-size: .8125rem; }
        .cms-bar select, .cms-bar input[type=text] { height: 2.1rem; padding: 0 .6rem; border: 1px solid rgb(209 213 219); border-radius: .5rem; background: #fff; color: inherit; font-size: .8125rem; }
        .cms-bar select { padding-right: 1.75rem; }
        .cms-bar input[type=text] { width: 7rem; text-align: right; }
        .cms-bar .cms-apply { height: 2.1rem; padding: 0 .9rem; border-radius: .5rem; border: 1px solid rgb(30 41 59); background: rgb(30 41 59); color: #fff; font-weight: 600; cursor: pointer; }
        .cms-bar .cms-apply:disabled { opacity: .45; cursor: not-allowed; }
        .cml-table .cms-tick { width: 1%; }
        .dark .cms-bar select, .dark .cms-bar input[type=text] { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .dark .cms-bar .cms-apply { background: rgb(226 232 240); color: rgb(15 23 42); border-color: rgb(226 232 240); }
    </style>
@endif
<div @if ($ticks) x-data="{ ids: @js($lines->pluck('id')->map(fn ($id) => (string) $id)->values()->all()), ticked: $wire.entangle('ticked') }" @endif>
@if ($ticks)
    <div class="cms-bar">
        <strong>Adjustment</strong>
        <select wire:model="adjustType" aria-label="Adjustment type">
            <option value="percent">%</option>
            <option value="fixed">Fixed amount (RM)</option>
        </select>
        <input type="text" inputmode="decimal" autocomplete="off" wire:model="adjustValue" placeholder="e.g. -5" aria-label="Adjustment value"
            x-on:input="const v = $el.value.replace(/[^0-9.\-]/g, '').replace(/(?!^)-/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v">
        <button type="button" class="cms-apply" wire:click="applyAdjustment" x-bind:disabled="ticked.length === 0">Apply to ticked rows</button>
        <span class="cml-sub" x-text="ticked.length ? 'CSNs ticked' : 'Tick the CSNs to adjust'"></span>
    </div>
@endif
<div class="cml-wrap">
    <table class="cml-table">
        <thead>
            <tr>
                @if ($ticks)
                    <th class="cms-tick"><input type="checkbox" aria-label="Tick all rows" x-bind:checked="ids.length > 0 && ticked.length === ids.length" x-on:change="ticked = $event.target.checked ? [...ids] : []"></th>
                @endif
                <th>CSN</th>
                <th>Date</th>
                <th>Customer DO No.</th>
                <th>Customer / consignee</th>
                <th>Leg · driver</th>
                <th class="cml-num">Sales amount</th>
                <th class="cml-num">System</th>
                <th class="cml-num">Commission (RM)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                @php $csn = $line->consignmentNote; $do = $line->deliveryOrder; @endphp
                <tr wire:key="cml-{{ $line->id }}">
                    @if ($ticks)
                        <td class="cms-tick"><input type="checkbox" value="{{ $line->id }}" x-model="ticked" aria-label="Tick {{ $csn?->number }}"></td>
                    @endif
                    <td>
                        <strong>@if ($csnUrl = \App\Support\CsnLink::url($csn))<a href="{{ $csnUrl }}" class="og-csn-link">{{ $csn->number }}</a>@else{{ $csn?->number ?? '—' }}@endif</strong>
                        <div class="cml-sub">{{ trim(($csn?->fromLocation?->name ?? '').' → '.($csn?->toLocation?->name ?? ''), ' →') }}</div>
                    </td>
                    <td>{{ $csn?->issued_at?->format('d/m/Y') ?? '—' }}</td>
                    {{-- the customer's own DO number, the one keyed in the DO number box of the order (customer_do_number and the further ones), never the system's own do_number (client, 23 Dec 2026) --}}
                    <td>{{ collect([$csn?->customer_do_number])->merge((array) ($csn?->other_do_numbers ?? []))->filter()->unique()->implode(', ') ?: '—' }}</td>
                    <td>
                        {{ $csn?->customer?->company_name ?: ($csn?->customer_name ?: '—') }}
                        @if ($csn?->consignee_name)<div class="cml-sub">{{ $csn->consignee_name }}</div>@endif
                    </td>
                    <td>
                        {{ $do?->parent_do_id ? 'Subsheet' : 'Main' }} · {{ str_replace('_', ' ', $line->line_type) }}
                        <div class="cml-sub">{{ $line->driver?->name ?? 'Driver removed' }}</div>
                    </td>
                    <td class="cml-num">RM {{ number_format((float) ($csn?->amountBeforeTax() ?? 0), 2) }}</td>
                    <td class="cml-num">RM {{ number_format((float) ($line->system_amount ?? $line->amount), 2) }}</td>
                    <td class="cml-num">
                        @if ($editable)
                            <input type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.500ms="amounts.{{ $line->id }}" x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v" class="cml-input" aria-label="Commission for {{ $csn?->number }}">
                            @if (abs($this->enteredAmount($line) - (float) ($line->system_amount ?? $line->amount)) >= 0.005)
                                <div class="cml-sub cml-changed">changed</div>
                            @endif
                        @else
                            RM {{ number_format((float) $line->amount, 2) }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                @php $salesTotal = (float) $lines->unique('consignment_note_id')->sum(fn ($line) => (float) ($line->consignmentNote?->amountBeforeTax() ?? 0)); $commissionTotal = $lines->sum(fn ($line) => $this->enteredAmount($line)); @endphp
                <td colspan="{{ $ticks ? 6 : 5 }}"><strong>{{ $lines->pluck('consignment_note_id')->unique()->count() }} CSN(s)</strong></td>
                <td class="cml-num"><strong>RM {{ number_format($salesTotal, 2) }}</strong></td>
                <td></td>
                <td class="cml-num"><strong>RM {{ number_format($commissionTotal, 2) }}</strong></td>
            </tr>
        </tfoot>
    </table>
</div>
</div>
