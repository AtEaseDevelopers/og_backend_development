{{-- A lorry's commission lines in the columns of the client's "Commission Adjustment Processing" screen (client,
     8 Dec 2026): Job No., Date, BR, AC Amount, Expenses, Sales Amt, Master Cost, PSO Cost, PSI Cost, Total Cost,
     L. Income, Estimate, Adjustment, Gross Profit, AT Amount. Filled with what the system has (job, date, branch,
     sales amount, the adjustment made); the others are there and blank for now. A tick per row and the adjustment
     above (% or RM) change the commission of the ticked rows; the commission stays editable row by row. --}}
@php
    $rows = $lines->sortBy(fn ($line) => ($line->deliveryOrder?->jobSheet?->operating_date?->format('Y-m-d') ?? '9999').'|'.($line->deliveryOrder?->jobSheet?->number ?? '').'|'.$line->id)->values();
    $ids = $rows->pluck('id')->map(fn ($id) => (string) $id)->all();
    $system = fn ($line) => (float) ($line->system_amount ?? $line->amount);
    $salesTotal = (float) $rows->unique('consignment_note_id')->sum(fn ($line) => (float) ($line->consignmentNote?->amountBeforeTax() ?? 0));
    $commissionTotal = (float) $rows->sum(fn ($line) => $this->enteredAmount($line));
    $adjustTotal = (float) $rows->sum(fn ($line) => $this->enteredAmount($line) - $system($line));
@endphp
<style>
    .cms-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; margin-bottom: .6rem; font-size: .8125rem; }
    .cms-bar select, .cms-bar input[type=text] { height: 2.1rem; padding: 0 .6rem; border: 1px solid rgb(209 213 219); border-radius: .5rem; background: #fff; color: inherit; font-size: .8125rem; }
    .cms-bar select { padding-right: 1.75rem; }
    .cms-bar input[type=text] { width: 7rem; text-align: right; }
    .cms-bar .cms-apply { height: 2.1rem; padding: 0 .9rem; border-radius: .5rem; border: 1px solid rgb(30 41 59); background: rgb(30 41 59); color: #fff; font-weight: 600; cursor: pointer; }
    .cms-bar .cms-apply:disabled { opacity: .45; cursor: not-allowed; }
    .cms-table th, .cms-table td { padding: .45rem .6rem !important; }
    .cms-table td.cms-blank { color: rgb(203 213 225); text-align: right; }
    .cms-table .cms-tick { width: 1%; }
    .cms-table .cms-own { background: rgb(240 249 255); }
    .cms-table .cml-input { width: 6.5rem; }
    .cms-neg { color: rgb(185 28 28); }
    .cms-pos { color: rgb(21 128 61); }
    .dark .cms-bar select, .dark .cms-bar input[type=text] { background: rgb(17 24 39); border-color: rgb(55 65 81); }
    .dark .cms-bar .cms-apply { background: rgb(226 232 240); color: rgb(15 23 42); border-color: rgb(226 232 240); }
    .dark .cms-table td.cms-blank { color: rgb(71 85 105); }
    .dark .cms-table .cms-own { background: rgb(30 41 59 / .6); }
</style>

<div x-data="{ ids: @js($ids), ticked: $wire.entangle('ticked') }">
    @if ($editable)
        <div class="cms-bar">
            <strong>Adjustment</strong>
            <select wire:model="adjustType" aria-label="Adjustment type">
                <option value="percent">%</option>
                <option value="fixed">Fixed amount (RM)</option>
            </select>
            <input type="text" inputmode="decimal" autocomplete="off" wire:model="adjustValue" placeholder="e.g. -5" aria-label="Adjustment value"
                x-on:input="const v = $el.value.replace(/[^0-9.\-]/g, '').replace(/(?!^)-/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v">
            <button type="button" class="cms-apply" wire:click="applyAdjustment" x-bind:disabled="ticked.length === 0">Apply to ticked rows</button>
            <span class="cml-sub" x-text="ticked.length ? ticked.length + ' row(s) ticked' : 'Tick the rows to adjust'"></span>
        </div>
    @endif

    <div class="cml-wrap">
        <table class="cml-table cms-table">
            <thead>
                <tr>
                    @if ($editable)
                        <th class="cms-tick"><input type="checkbox" aria-label="Tick all rows" x-bind:checked="ids.length > 0 && ticked.length === ids.length" x-on:change="ticked = $event.target.checked ? [...ids] : []"></th>
                    @endif
                    <th>Job No.</th>
                    <th>Date</th>
                    <th>BR</th>
                    <th class="cml-num">AC Amount</th>
                    <th class="cml-num">Expenses</th>
                    <th class="cml-num">Sales Amt</th>
                    <th class="cml-num">Master Cost</th>
                    <th class="cml-num">PSO Cost</th>
                    <th class="cml-num">PSI Cost</th>
                    <th class="cml-num">Total Cost</th>
                    <th class="cml-num">L. Income</th>
                    <th class="cml-num">Estimate</th>
                    <th class="cml-num">Adjustment</th>
                    <th class="cml-num">Gross Profit</th>
                    <th class="cml-num">AT Amount</th>
                    <th class="cml-num cms-own">System</th>
                    <th class="cml-num cms-own">Commission (RM)</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $line)
                    @php
                        $csn = $line->consignmentNote;
                        $sheet = $line->deliveryOrder?->jobSheet;
                        $adjust = round($this->enteredAmount($line) - $system($line), 2);
                    @endphp
                    <tr wire:key="cms-{{ $line->id }}">
                        @if ($editable)
                            <td class="cms-tick"><input type="checkbox" value="{{ $line->id }}" x-model="ticked" aria-label="Tick {{ $csn?->number }}"></td>
                        @endif
                        <td>
                            @if ($sheet)
                                <a href="{{ \App\Filament\Resources\CommissionBatchResource::getUrl('job-sheet', ['record' => $this->getBatch(), 'jobSheet' => $sheet->id]) }}" style="font-weight:600;color:rgb(37 99 235)">{{ $sheet->number }}</a>
                            @else
                                <strong>—</strong>
                            @endif
                            <div class="cml-sub" style="white-space:nowrap">{{ $csn?->number ?? '—' }}</div>
                            <div class="cml-sub" style="white-space:nowrap">{{ $line->driver?->name ?? 'Driver removed' }}</div>
                        </td>
                        <td style="white-space:nowrap">{{ ($sheet?->operating_date ?? $csn?->issued_at)?->format('d/m/Y') ?? '—' }}</td>
                        <td>{{ \Illuminate\Support\Str::of((string) $csn?->number)->match('/^[A-Z]+/') ?: '—' }}</td>
                        <td class="cms-blank">—</td>
                        <td class="cms-blank">—</td>
                        <td class="cml-num">{{ number_format((float) ($csn?->amountBeforeTax() ?? 0), 2) }}</td>
                        <td class="cms-blank">—</td>
                        <td class="cms-blank">—</td>
                        <td class="cms-blank">—</td>
                        <td class="cms-blank">—</td>
                        <td class="cms-blank">—</td>
                        <td class="cms-blank">—</td>
                        <td class="cml-num @if ($adjust < 0) cms-neg @elseif ($adjust > 0) cms-pos @endif">{{ abs($adjust) >= 0.005 ? number_format($adjust, 2) : '' }}</td>
                        <td class="cms-blank">—</td>
                        <td class="cms-blank">—</td>
                        <td class="cml-num cms-own">{{ number_format($system($line), 2) }}</td>
                        <td class="cml-num cms-own">
                            @if ($editable)
                                <input type="text" inputmode="decimal" autocomplete="off" wire:model.live.debounce.500ms="amounts.{{ $line->id }}" x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v" class="cml-input" aria-label="Commission of {{ $csn?->number }}">
                            @else
                                {{ number_format((float) $line->amount, 2) }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="{{ $editable ? 4 : 3 }}"><strong>{{ $rows->pluck('deliveryOrder.job_sheet_id')->filter()->unique()->count() }} job(s) · {{ $rows->pluck('consignment_note_id')->unique()->count() }} CSN(s)</strong></td>
                    <td></td>
                    <td></td>
                    <td class="cml-num"><strong>{{ number_format($salesTotal, 2) }}</strong></td>
                    <td colspan="6"></td>
                    <td class="cml-num"><strong>{{ abs($adjustTotal) >= 0.005 ? number_format($adjustTotal, 2) : '' }}</strong></td>
                    <td colspan="2"></td>
                    <td class="cml-num cms-own"><strong>{{ number_format((float) $rows->sum(fn ($line) => $system($line)), 2) }}</strong></td>
                    <td class="cml-num cms-own"><strong>{{ number_format($commissionTotal, 2) }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
