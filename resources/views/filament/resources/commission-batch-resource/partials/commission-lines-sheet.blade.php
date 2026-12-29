{{-- A lorry's commission lines in the columns of the client's "Commission Adjustment Processing" screen (client,
     8 Dec 2026): Job No., Date, BR, AC Amount, Expenses, Sales Amt, Master Cost, PSO Cost, PSI Cost, Total Cost,
     L. Income, Estimate, Adjustment, Gross Profit, AT Amount. Filled with what the system has (job, date, branch,
     sales amount, the adjustment made); the others are there and blank for now. A tick per row and the adjustment
     above (% or RM) change the commission of the ticked rows; the commission stays editable row by row.
     The columns the client asked for on 9 Dec 2026 (user, 10 Dec 2026: this page): Job No., Job Date, Amount,
     Expenses, PSO, PSI, Total Cost, Adjustment, Return (Y/N) - then the system's commission and the one to pay.
     Amount is the CSN's amount before tax; Return is Y when the CSN came back (its returned date in the batch);
     One row per job (client, 23 Dec 2026): the job's CSNs are on the job's own page, opened from its number.
     Expenses are the additional charges of the job's CSNs, PSO and PSI the job's PSO / PSI commission lines, and
     Total Cost their sum. A job's commission typed here is shared over its lines by what each had.
     The client's layout of 30 Dec 2026 ("Cost adjustment layout"): Job No, Job Date, AC Amount, Expenses, Sales
     Amount, Master Cost, PSO, PSI, Lorry Income, Adjustment (RM), Return, System, Cost Adjustment - see
     App\Support\CommissionJobFigures. Total Cost is gone. The adjustment above: a % comes off the Lorry Income
     ("25" leaves 75%), a fixed amount is the cost itself. --}}
@php
    $rows = $lines->sortBy(fn ($line) => ($line->deliveryOrder?->jobSheet?->operating_date?->format('Y-m-d') ?? '9999').'|'.($line->deliveryOrder?->jobSheet?->number ?? '').'|'.$line->id)->values();
    $ids = $rows->pluck('id')->map(fn ($id) => (string) $id)->all();
    $jobs = $rows->groupBy(fn ($line) => (int) ($line->deliveryOrder?->job_sheet_id ?? 0));
    $expensesOf = fn ($group) => (float) $group->unique('consignment_note_id')->sum(fn ($line) => (float) ($line->consignmentNote?->extraChargesTotal() ?? 0));
    $typeOf = fn ($group, string $type) => (float) $group->where('line_type', $type)->sum(fn ($line) => $this->enteredAmount($line));
    $system = fn ($line) => (float) ($line->system_amount ?? $line->amount);
    $salesTotal = (float) $rows->unique('consignment_note_id')->sum(fn ($line) => (float) ($line->consignmentNote?->amountBeforeTax() ?? 0));
    $commissionTotal = (float) $rows->sum(fn ($line) => $this->enteredAmount($line));
    $figuresOf = fn ($group) => \App\Support\CommissionJobFigures::of($group, fn ($line) => $this->enteredAmount($line));
    $jobFigures = $jobs->map($figuresOf);
    $sum = \App\Support\CommissionJobFigures::total($jobFigures);
    $signed = fn (float $v) => abs($v) < 0.005 ? '' : ($v > 0 ? '+' : '−').number_format(abs($v), 2);
    $adjustTotal = (float) $rows->sum(fn ($line) => $this->enteredAmount($line) - $system($line));
    // the CSNs of the batch that came back
    $returned = \App\Domains\Commission\Models\CommissionBatchCsn::query()
        ->where('commission_batch_id', $this->getBatch()->id)
        ->whereIn('consignment_note_id', $rows->pluck('consignment_note_id')->filter()->unique())
        ->whereNotNull('returned_at')
        ->pluck('returned_at', 'consignment_note_id');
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
            <input type="text" inputmode="decimal" autocomplete="off" wire:model="adjustValue" placeholder="e.g. 25" aria-label="Adjustment value"
                x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v">
            <button type="button" class="cms-apply" wire:click="applyAdjustment" x-bind:disabled="ticked.length === 0">Apply to ticked rows</button>
            <span class="cml-sub" x-text="ticked.length ? 'Jobs ticked' : 'Tick the jobs to adjust'"></span>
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
                    <th>Job Date</th>
                    <th class="cml-num">AC Amount</th>
                    <th class="cml-num">Expenses</th>
                    <th class="cml-num">Sales Amount</th>
                    <th class="cml-num">Master Cost</th>
                    <th class="cml-num">PSO</th>
                    <th class="cml-num">PSI</th>
                    <th class="cml-num">Lorry Income</th>
                    <th class="cml-num">Adjustment</th>
                    <th style="text-align:center">Return</th>
                    <th class="cml-num cms-own">System</th>
                    <th class="cml-num cms-own">Cost Adjustment</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($jobs as $sheetId => $group)
                    @php
                        $sheet = $group->first()->deliveryOrder?->jobSheet;
                        $jobIds = $group->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
                        $csnIds = $group->pluck('consignment_note_id')->filter()->unique();
                        $back = $csnIds->filter(fn ($id) => isset($returned[$id]))->count();
                        $expenses = $expensesOf($group);
                        $pso = $typeOf($group, 'pso');
                        $psi = $typeOf($group, 'psi');
                        $jobCommission = (float) $group->sum(fn ($line) => $this->enteredAmount($line));
                        $allVoided = $group->every(fn ($line) => (bool) $line->voided_at);
                    @endphp
                    {{-- a job of a voided order stays, grey (user, 10 Dec 2026) --}}
                    <tr wire:key="cms-job-{{ $sheetId }}" @if ($allVoided) style="color:rgb(148 163 184);background:rgb(248 250 252)" title="Order voided" @endif>
                        @if ($editable)
                            <td class="cms-tick" x-data="{ job: @js($jobIds) }"><input type="checkbox" x-bind:checked="job.every(id => ticked.includes(id))" x-on:change="ticked = $event.target.checked ? [...new Set([...ticked, ...job])] : ticked.filter(id => ! job.includes(id))" aria-label="Tick job {{ $sheet?->number }}"></td>
                        @endif
                        <td>
                            @if ($sheet)
                                <a href="{{ \App\Filament\Resources\CommissionBatchResource::getUrl('job-sheet', ['record' => $this->getBatch(), 'jobSheet' => $sheet->id]) }}" style="font-weight:600;color:rgb(37 99 235)" title="Open the CSNs of this job">{{ $sheet->number }}</a>
                            @else
                                <strong>No job</strong>
                            @endif
                            <div class="cml-sub" style="white-space:nowrap">{{ $csnIds->count() }} CSN(s)</div>
                            <div class="cml-sub" style="white-space:nowrap">{{ $group->map(fn ($line) => $line->driver?->name ?? 'Driver removed')->unique()->implode(', ') }}</div>
                        </td>
                        <td style="white-space:nowrap">{{ ($sheet?->operating_date ?? $group->first()->consignmentNote?->issued_at)?->format('d/m/Y') ?? '—' }}</td>
                        @php $f = $jobFigures[$sheetId]; @endphp
                        <td class="cml-num">{{ number_format($f['ac'], 2) }}</td>
                        <td class="cml-num">{{ number_format($f['expenses'], 2) }}</td>
                        <td class="cml-num">{{ number_format($f['sales'], 2) }}</td>
                        {{-- a job of a transfer code only: Sales Amount x the code's main lorry % --}}
                        <td class="cml-num">{{ $f['master'] !== null ? number_format($f['master'], 2) : '' }}</td>
                        <td class="cml-num">{{ $f['pso'] > 0 ? number_format($f['pso'], 2) : '' }}</td>
                        <td class="cml-num">{{ $f['psi'] > 0 ? number_format($f['psi'], 2) : '' }}</td>
                        <td class="cml-num">{{ number_format($f['income'], 2) }}</td>
                        {{-- the adjustment made, RM: Cost Adjustment less System --}}
                        <td @class(['cml-num', 'cms-neg' => $f['adjustment'] < 0, 'cms-pos' => $f['adjustment'] > 0])>{{ $signed($f['adjustment']) }}</td>
                        <td style="text-align:center;font-weight:600" title="{{ $back }} of {{ $csnIds->count() }} CSN(s) returned">{{ $csnIds->isNotEmpty() && $back === $csnIds->count() ? 'Y' : 'N' }}</td>
                        <td class="cml-num cms-own">{{ number_format($f['system'], 2) }}</td>
                        <td class="cml-num cms-own">
                            @if ($editable)
                                {{-- changed and left (or Enter): shared over the job's lines; Save keeps it --}}
                                <input type="text" inputmode="decimal" autocomplete="off" class="cml-input" wire:key="cms-in-{{ $sheetId }}-{{ number_format($jobCommission, 2, '.', '') }}" value="{{ number_format($jobCommission, 2, '.', '') }}" aria-label="Commission of job {{ $sheet?->number }}"
                                    x-data x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v"
                                    x-on:keydown.enter.prevent="$el.blur()"
                                    x-on:change="$wire.setJobAmount(@js($jobIds), $el.value)">
                            @else
                                {{ number_format((float) $group->sum('amount'), 2) }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="{{ $editable ? 3 : 2 }}"><strong>{{ $rows->pluck('deliveryOrder.job_sheet_id')->filter()->unique()->count() }} job(s) · {{ $rows->pluck('consignment_note_id')->unique()->count() }} CSN(s)</strong></td>
                    <td class="cml-num"><strong>{{ number_format($sum['ac'], 2) }}</strong></td>
                    <td class="cml-num"><strong>{{ number_format($sum['expenses'], 2) }}</strong></td>
                    <td class="cml-num"><strong>{{ number_format($sum['sales'], 2) }}</strong></td>
                    <td class="cml-num"><strong>{{ $sum['master'] > 0 ? number_format($sum['master'], 2) : '' }}</strong></td>
                    <td class="cml-num"><strong>{{ number_format($sum['pso'], 2) }}</strong></td>
                    <td class="cml-num"><strong>{{ number_format($sum['psi'], 2) }}</strong></td>
                    <td class="cml-num"><strong>{{ number_format($sum['income'], 2) }}</strong></td>
                    <td class="cml-num"><strong>{{ $signed($sum['adjustment']) }}</strong></td>
                    <td></td>
                    <td class="cml-num cms-own"><strong>{{ number_format($sum['system'], 2) }}</strong></td>
                    <td class="cml-num cms-own"><strong>{{ number_format($commissionTotal, 2) }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
