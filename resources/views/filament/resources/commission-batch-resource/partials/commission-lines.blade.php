{{-- The CSNs of one job on the job's commission page, in the columns of the client's layout (30 Dec 2026): CSN, Date,
     DO, From, To, Customer / consignee, Items, AC Amount, Expenses, Sales Amount, System, Cost Adjustment. A CSN row
     keeps the system's own figure; the adjustment made to the job is a row of its own under them ("Adjustment", RM),
     and the job's Cost Adjustment is keyed in on the total row - or by the Adjustment box above (a % comes off the
     job's Lorry Income, a fixed amount is the cost itself). It is shared over the job's lines when saved.
     It was a commission box per line with a tick per row (28 Dec 2026). --}}
@php
    $adjusts = $editable && ($adjust ?? false);
    $ids = $lines->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    $f = \App\Support\CommissionJobFigures::of($lines, fn ($line) => $this->enteredAmount($line));
    $seen = [];
    // quantity, unit and item as everywhere else (QuantityLabel): no product code as a unit, no unit that repeats the item
    $itemsOf = fn ($csn) => collect($csn?->lines ?? [])->filter(fn ($l) => ($l->charge_type ?? null) !== 'extra' && filled($l->item_name))
        ->map(fn ($l) => \App\Support\QuantityLabel::withItem($l->quantity, $l->uom, $l->item_name))->implode(', ');
@endphp
@if ($adjusts)
    <style>
        .cms-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; margin-bottom: .6rem; font-size: .8125rem; }
        .cms-bar select, .cms-bar input[type=text] { height: 2.1rem; padding: 0 .6rem; border: 1px solid rgb(209 213 219); border-radius: .5rem; background: #fff; color: inherit; font-size: .8125rem; }
        .cms-bar select { padding-right: 1.75rem; }
        .cms-bar input[type=text] { width: 7rem; text-align: right; }
        .cms-bar .cms-apply { height: 2.1rem; padding: 0 .9rem; border-radius: .5rem; border: 1px solid rgb(30 41 59); background: rgb(30 41 59); color: #fff; font-weight: 600; cursor: pointer; }
        .dark .cms-bar select, .dark .cms-bar input[type=text] { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .dark .cms-bar .cms-apply { background: rgb(226 232 240); color: rgb(15 23 42); border-color: rgb(226 232 240); }
    </style>
    <div class="cms-bar">
        <strong>Adjustment</strong>
        <select wire:model="adjustType" aria-label="Adjustment type">
            <option value="percent">%</option>
            <option value="fixed">Fixed amount (RM)</option>
        </select>
        <input type="text" inputmode="decimal" autocomplete="off" wire:model="adjustValue" placeholder="e.g. 25" aria-label="Adjustment value"
            x-data x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v">
        <button type="button" class="cms-apply" wire:click="applyAdjustment(true)">Apply</button>
        <span class="cml-sub">Lorry income RM {{ number_format($f['income'], 2) }}</span>
    </div>
@endif
<style>
    .cml-table td.cml-adj-row { font-weight: 600; }
    .cms-neg { color: rgb(185 28 28); }
    .cms-pos { color: rgb(21 128 61); }
</style>
<div class="cml-wrap">
    <table class="cml-table">
        <thead>
            <tr>
                <th>CSN</th>
                <th>Date</th>
                <th>DO</th>
                <th>From</th>
                <th>To</th>
                <th>Customer / consignee</th>
                <th>Items</th>
                <th class="cml-num">AC Amount</th>
                <th class="cml-num">Expenses</th>
                <th class="cml-num">Sales Amount</th>
                <th class="cml-num">System</th>
                <th class="cml-num">Cost Adjustment</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                @php
                    $csn = $line->consignmentNote;
                    $do = $line->deliveryOrder;
                    // a CSN with two lines (two drivers, a pickup leg): its amounts once, on its first line
                    $first = ! isset($seen[$line->consignment_note_id]);
                    $seen[$line->consignment_note_id] = true;
                    $ac = (float) ($csn?->amountBeforeTax() ?? 0);
                    $exp = (float) ($csn?->extraChargesTotal() ?? 0);
                @endphp
                <tr wire:key="cml-{{ $line->id }}">
                    <td>
                        <strong>@if ($csnUrl = \App\Support\CsnLink::url($csn))<a href="{{ $csnUrl }}" class="og-csn-link">{{ $csn->number }}</a>@else{{ $csn?->number ?? '—' }}@endif</strong>
                        <div class="cml-sub">{{ $line->driver?->name ?? 'Driver removed' }}@if ($do?->parent_do_id || ! in_array($line->line_type, ['delivery', null], true)) · {{ $do?->parent_do_id ? 'Subsheet' : 'Main' }} {{ str_replace('_', ' ', (string) $line->line_type) }}@endif</div>
                    </td>
                    <td style="white-space:nowrap">{{ $csn?->issued_at?->format('d/m/Y') ?? '—' }}</td>
                    {{-- the customer's own DO number, never the system's own do_number (client, 23 Dec 2026) --}}
                    <td>{{ implode(', ', $csn?->customerDoNumbers() ?? []) ?: '—' }}</td>
                    <td>{{ $csn?->fromLocation?->name ?? '—' }}</td>
                    <td>{{ $csn?->toLocation?->name ?? '—' }}</td>
                    <td>
                        {{ $csn?->customer?->company_name ?: ($csn?->customer_name ?: '—') }}
                        @if ($csn?->consignee_name)<div class="cml-sub">{{ $csn->consignee_name }}</div>@endif
                    </td>
                    <td>{{ $first ? ($itemsOf($csn) ?: '—') : '' }}</td>
                    <td class="cml-num">{{ $first ? number_format($ac, 2) : '' }}</td>
                    <td class="cml-num">{{ $first ? number_format($exp, 2) : '' }}</td>
                    <td class="cml-num">{{ $first ? number_format($ac - $exp, 2) : '' }}</td>
                    <td class="cml-num">{{ number_format((float) ($line->system_amount ?? $line->amount), 2) }}</td>
                    <td class="cml-num"></td>
                </tr>
            @endforeach
            {{-- the adjustment made to the job, a row of its own (client, 30 Dec 2026) --}}
            <tr>
                <td colspan="11" class="cml-adj-row">Adjustment</td>
                <td @class(['cml-num', 'cml-adj-row', 'cms-neg' => $f['adjustment'] < 0, 'cms-pos' => $f['adjustment'] > 0])>{{ abs($f['adjustment']) < 0.005 ? '0.00' : ($f['adjustment'] > 0 ? '+' : '−').number_format(abs($f['adjustment']), 2) }}</td>
            </tr>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="7"><strong>{{ $lines->pluck('consignment_note_id')->unique()->count() }} CSN(s)</strong></td>
                <td class="cml-num"><strong>{{ number_format($f['ac'], 2) }}</strong></td>
                <td class="cml-num"><strong>{{ number_format($f['expenses'], 2) }}</strong></td>
                <td class="cml-num"><strong>{{ number_format($f['sales'], 2) }}</strong></td>
                <td class="cml-num"><strong>{{ number_format($f['system'], 2) }}</strong></td>
                <td class="cml-num">
                    @if ($editable)
                        {{-- the job's cost, keyed in directly: changed and left (or Enter); Save keeps it --}}
                        <input type="text" inputmode="decimal" autocomplete="off" class="cml-input" wire:key="cml-job-{{ number_format($f['cost'], 2, '.', '') }}" value="{{ number_format($f['cost'], 2, '.', '') }}" aria-label="Cost adjustment of this job"
                            x-data x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v"
                            x-on:keydown.enter.prevent="$el.blur()"
                            x-on:change="$wire.setJobAmount(@js($ids), $el.value)">
                    @else
                        <strong>{{ number_format($f['cost'], 2) }}</strong>
                    @endif
                </td>
            </tr>
        </tfoot>
    </table>
</div>
