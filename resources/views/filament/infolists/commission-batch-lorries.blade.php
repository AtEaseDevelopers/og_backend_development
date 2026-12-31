{{-- Commission batch: the commission per lorry (one PO per lorry) and what each of its drivers earned, filtered by
     lorry or lorry company (the driver list's columns, on the lorry's default driver; user, 21 Oct 2026); lorry groups
     are no longer used (user, 13 Nov 2026) --}}
@php
    $batch = $getRecord();
    $lines = \App\Domains\Commission\Models\CommissionLineItem::query()
        ->whereIn('commission_slip_id', $batch->slips()->select('id'))
        ->where('is_hidden', false)
        ->with(['driver:id,name,lorry_company_code,lorry_company', 'lorry:id,registration_no,branch_id,default_driver_id', 'lorry.branch:id,name', 'lorry.defaultDriver:id,lorry_company_code,lorry_company', 'deliveryOrder:id,job_sheet_id', 'deliveryOrder.jobSheet:id,number,kind,transfer_code,company_id', 'consignmentNote:id,total_amount,tax_amount,rounding_amount', 'consignmentNote.lines:id,consignment_note_id,charge_type,line_total', 'slip:id,status'])
        ->get();
    $byLorry = $lines->groupBy(fn ($line) => (int) $line->lorry_id);
    // the lorry's company: its default driver's (the driver list), else a driver on its lines
    $companyOf = fn ($group) => $group->first()->lorry?->defaultDriver ?? $group->pluck('driver')->filter(fn ($d) => filled($d?->lorry_company))->first();
    $companies = $byLorry->map(fn ($g) => $companyOf($g)?->lorry_company)->filter()->unique()->sort()->values();
    // a Lorry filter too (user, 3 Nov 2026)
    $lorryNumbers = $byLorry->map(fn ($g) => $g->first()->lorry?->registration_no)->filter()->unique()->sort()->values();
    // the commission is keyed in here too while the batch is a draft (user, 9 Dec 2026)
    $editable = $batch->status === 'draft';
@endphp
<style>
    .cbl-wrap { border: 1px solid rgb(229 231 235); border-radius: .75rem; overflow: hidden; overflow-x: auto; }
    .cbl-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .875rem; }
    .cbl-table th, .cbl-table td { padding: .55rem .9rem; border-bottom: 1px solid rgb(229 231 235); text-align: left; vertical-align: top; }
    .cbl-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; color: rgb(100 116 139); background: rgb(248 250 252); font-weight: 600; white-space: nowrap; }
    .cbl-table .cbl-num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .cbl-table tbody tr { cursor: pointer; }
    .cbl-table tbody tr:hover td { background: rgb(248 250 252); }
    .cbl-sub { font-size: .75rem; color: rgb(100 116 139); }
    .cbl-input { width: 6.5rem; height: 1.9rem; padding: 0 .5rem; text-align: right; border: 1px solid rgb(209 213 219); border-radius: .4rem; background: #fff; color: inherit; font-size: .875rem; font-weight: 600; font-variant-numeric: tabular-nums; }
    .dark .cbl-input { background: rgb(17 24 39); border-color: rgb(55 65 81); }
    .cbl-filters { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1.25rem; margin-bottom: .6rem; font-size: .8rem; color: rgb(100 116 139); }
    .cbl-select { margin-left: .35rem; font-size: .8rem; padding: .25rem 1.75rem .25rem .5rem; border: 1px solid rgb(209 213 219); border-radius: .4rem; background-color: #fff; color: inherit; }
    .cbl-export { margin-left: auto; display: inline-flex; align-items: center; gap: .35rem; padding: .3rem .75rem; border: 1px solid rgb(209 213 219); border-radius: .4rem; background: #fff; color: rgb(30 41 59); font-size: .8rem; font-weight: 600; cursor: pointer; }
    .cbl-export:hover { background: rgb(248 250 252); }
    .dark .cbl-export { background: rgb(17 24 39); border-color: rgb(55 65 81); color: rgb(229 231 235); }
    .dark .cbl-wrap, .dark .cbl-table th, .dark .cbl-table td { border-color: rgb(55 65 81); }
    .dark .cbl-table th { background: rgb(17 24 39); color: rgb(148 163 184); }
    .dark .cbl-table tbody tr:hover td { background: rgb(31 41 55); }
    .dark .cbl-sub, .dark .cbl-filters { color: rgb(148 163 184); }
    .dark .cbl-select { background-color: rgb(17 24 39); border-color: rgb(55 65 81); color: rgb(229 231 235); }
</style>
@if ($byLorry->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No commission line yet: the returned CSNs' deliveries have no driver, or no CSN was returned before the cutoff.</p>
@else
    {{-- tick lorries and generate their PO in one go (user, 10 Dec 2026), while the batch is a draft --}}
    <div class="cbl-panel" x-data="{ picked: [], busy: false }">
        @if ($editable)
            <div class="cbl-filters" x-show="picked.length" x-cloak style="margin-bottom:.5rem">
                <span x-text="picked.length + ' lorr' + (picked.length === 1 ? 'y' : 'ies') + ' ticked'"></span>
                <button type="button" class="cbl-export" style="margin-left:0" x-bind:disabled="busy"
                    x-on:click="busy = true; $wire.generateLorryPos(picked).then(() => { picked = []; busy = false })">Generate PO</button>
            </div>
        @endif
        @if ($companies->isNotEmpty() || $lorryNumbers->isNotEmpty())
            <div class="cbl-filters" data-cbl-pdf="{{ route('filament.admin.commission-batches.lorries.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'batch' => $batch->id]) }}">
                <label>Lorry
                    <select class="cbl-select" data-cbl-filter="lorry" aria-label="Filter by lorry">
                        <option value="">All</option>
                        @foreach ($lorryNumbers as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                    </select>
                </label>
                <label>Lorry company
                    <select class="cbl-select" data-cbl-filter="company" aria-label="Filter by lorry company">
                        <option value="">All</option>
                        @foreach ($companies as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
                    </select>
                </label>
                <span data-cbl-count></span>
                {{-- a PDF per lorry of the lorries shown (client, 8 Dec 2026): one lorry = its PDF, several = a zip --}}
                <button type="button" class="cbl-export" data-cbl-export title="One PDF per lorry shown">Export PDF</button>
            </div>
        @endif
        <div class="cbl-wrap">
            <table class="cbl-table">
                <thead>
                    <tr>
                        @if ($editable)
                            <th style="width:1%"><input type="checkbox" aria-label="Tick every lorry" x-on:change="picked = $el.checked ? [...$root.querySelectorAll('tbody tr')].filter(r => r.style.display !== 'none').map(r => r.querySelector('[data-cbl-pick]')?.value).filter(Boolean) : []"></th>
                        @endif
                        <th>Lorry</th>
                        <th>Lorry company</th>
                        {{-- client, 23 Dec 2026: no Company (it is above), no CSNs, no Commission rule, the drivers without
                             what each earned. Client, 31 Dec 2026: from Sales Amount on, the columns of the lorry's page -
                             Sales Amount, Master Cost, PSO, PSI, Lorry Income, Cost Adjustment (the sum of the lorry's jobs,
                             App\Support\CommissionJobFigures); Expenses and Total cost are gone --}}
                        <th>Drivers</th>
                        <th class="cbl-num">Jobs</th>
                        <th class="cbl-num">Sales Amount</th>
                        <th class="cbl-num">Master Cost</th>
                        <th class="cbl-num">PSO</th>
                        <th class="cbl-num">PSI</th>
                        <th class="cbl-num">Lorry Income</th>
                        <th class="cbl-num">Cost Adjustment</th>
                        <th>PO</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($byLorry as $lorryId => $group)
                        @php
                            $lorry = $group->first()->lorry;
                            $url = $lorryId ? \App\Filament\Resources\CommissionBatchResource::getUrl('lorry', ['record' => $batch, 'lorry' => $lorryId]) : null;
                            $drivers = $group->groupBy(fn ($line) => $line->driver?->name ?? 'Driver removed')->map(fn ($l) => (float) $l->sum('amount'));
                            $poStatus = $group->pluck('slip.status')->unique()->implode(', ');
                            $commission = (float) $group->sum('amount');
                            $company = $companyOf($group);
                            // the lorry's figures: the sum of its jobs', as its own page lists them
                            $f = \App\Support\CommissionJobFigures::total($group->groupBy(fn ($line) => (int) ($line->deliveryOrder?->job_sheet_id ?? 0))->map(fn ($job) => \App\Support\CommissionJobFigures::of($job))->values());
                            $totals = ($totals ?? ['sales' => 0, 'master' => 0, 'pso' => 0, 'psi' => 0, 'income' => 0, 'commission' => 0]);
                            foreach (['sales', 'master', 'pso', 'psi', 'income'] as $key) {
                                $totals[$key] += $f[$key];
                            }
                            $totals['commission'] += $commission;
                        @endphp
                        <tr data-lorry-id="{{ $lorryId }}" data-lorry="{{ $lorry?->registration_no }}" data-company="{{ $company?->lorry_company }}" @if ($url) onclick="window.location='{{ $url }}'" title="Open lorry {{ $lorry?->registration_no }}" @endif>
                            @if ($editable)
                                <td onclick="event.stopPropagation()" style="cursor:default">@if ($lorryId)<input type="checkbox" data-cbl-pick value="{{ $lorryId }}" x-model="picked" aria-label="Tick lorry {{ $lorry?->registration_no }}">@endif</td>
                            @endif
                            <td><strong>{{ $lorry?->registration_no ?? 'No lorry' }}</strong></td>
                            <td>
                                {{ $company?->lorry_company ?: '—' }}
                                @if ($company?->lorry_company_code)<div class="cbl-sub">{{ $company->lorry_company_code }}</div>@endif
                            </td>
                            <td>
                                @foreach ($drivers as $name => $amount)
                                    <div>{{ $name }}</div>
                                @endforeach
                            </td>
                            <td class="cbl-num">{{ $group->pluck('deliveryOrder.job_sheet_id')->filter()->unique()->count() }}</td>
                            <td class="cbl-num">{{ number_format($f['sales'], 2) }}</td>
                            <td class="cbl-num">{{ $f['master'] > 0 ? number_format($f['master'], 2) : '' }}</td>
                            <td class="cbl-num">{{ $f['pso'] > 0 ? number_format($f['pso'], 2) : '' }}</td>
                            <td class="cbl-num">{{ $f['psi'] > 0 ? number_format($f['psi'], 2) : '' }}</td>
                            <td class="cbl-num">{{ number_format($f['income'], 2) }}</td>
                            <td class="cbl-num" @if ($editable && $lorryId) onclick="event.stopPropagation()" style="cursor:default" @endif>
                                @if ($editable && $lorryId)
                                    {{-- changed and left (or Enter): shared over the lorry's CSNs and saved --}}
                                    <input type="text" inputmode="decimal" autocomplete="off" class="cbl-input" wire:key="cbl-{{ $lorryId }}-{{ number_format($commission, 2, '.', '') }}" value="{{ number_format($commission, 2, '.', '') }}" aria-label="Cost adjustment of lorry {{ $lorry?->registration_no }}" title="Change and press Enter to save"
                                        x-data x-on:input="const v = $el.value.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'); if (v !== $el.value) $el.value = v"
                                        x-on:keydown.enter.prevent="$el.blur()"
                                        x-on:change="$wire.saveLorryCommission({{ $lorryId }}, $el.value)">
                                @else
                                    <strong>{{ number_format($commission, 2) }}</strong>
                                @endif
                            </td>
                            <td><span class="cbl-sub">{{ $poStatus === 'draft' ? 'Not saved yet' : ucfirst(str_replace('_', ' ', $poStatus)) }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="{{ $editable ? 5 : 4 }}"><strong>{{ $byLorry->count() }} lorr{{ $byLorry->count() === 1 ? 'y' : 'ies' }}</strong></td>
                        <td class="cbl-num"><strong>{{ number_format($totals['sales'] ?? 0, 2) }}</strong></td>
                        <td class="cbl-num"><strong>{{ ($totals['master'] ?? 0) > 0 ? number_format($totals['master'], 2) : '' }}</strong></td>
                        <td class="cbl-num"><strong>{{ ($totals['pso'] ?? 0) > 0 ? number_format($totals['pso'], 2) : '' }}</strong></td>
                        <td class="cbl-num"><strong>{{ ($totals['psi'] ?? 0) > 0 ? number_format($totals['psi'], 2) : '' }}</strong></td>
                        <td class="cbl-num"><strong>{{ number_format($totals['income'] ?? 0, 2) }}</strong></td>
                        <td class="cbl-num"><strong>{{ number_format($totals['commission'] ?? 0, 2) }}</strong></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
    <script>
        // the lorry / company filters hide the other lorries' rows (the footer keeps the batch's totals)
        document.querySelectorAll('.cbl-panel').forEach((panel) => {
            const selects = panel.querySelectorAll('[data-cbl-filter]');
            const rows = panel.querySelectorAll('tbody tr');
            const count = panel.querySelector('[data-cbl-count]');
            const apply = () => {
                let shown = 0;
                rows.forEach((row) => {
                    const ok = Array.from(selects).every((s) => ! s.value || row.dataset[s.dataset.cblFilter] === s.value);
                    row.style.display = ok ? '' : 'none';
                    shown += ok ? 1 : 0;
                });
                if (count) count.textContent = shown === rows.length ? '' : shown + ' of ' + rows.length + ' lorries shown';
            };
            selects.forEach((s) => s.addEventListener('change', apply));
            // Export PDF: the lorries shown only
            const button = panel.querySelector('[data-cbl-export]');
            if (button) button.addEventListener('click', () => {
                const ids = Array.from(rows).filter((row) => row.style.display !== 'none' && Number(row.dataset.lorryId) > 0).map((row) => row.dataset.lorryId);
                if (ids.length) window.location = panel.querySelector('[data-cbl-pdf]').dataset.cblPdf + '?lorries=' + ids.join(',');
            });
        });
    </script>
@endif
