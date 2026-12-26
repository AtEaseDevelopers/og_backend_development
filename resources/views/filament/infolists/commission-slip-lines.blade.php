{{-- The lines of a commission slip as one table (user, 8 Dec 2026: the boxes were hard to read): a row per
     delivery, its formula on a small line under it, the total at the foot. --}}
@php
    /** @var \App\Domains\Commission\Models\CommissionSlip $record */
    $record = $getRecord();
    $lines = $record->lines()->with(['consignmentNote:id,number', 'driver:id,name'])->orderBy('id')->get();
    $typeLabels = ['delivery' => 'Delivery', 'psi' => 'Pickup (PSI)', 'pso' => 'Pickup out (PSO)', 'subsheet' => 'Subsheet', 'transfer' => 'Transfer'];
    $flag = fn (bool $on) => $on ? '<span class="cs-yes">Yes</span>' : '<span class="cs-no">—</span>';
@endphp

<style>
    .cs-wrap { overflow-x: auto; border: 1px solid rgb(226 232 240); border-radius: .5rem; background: #fff; }
    .cs-lines { width: 100%; border-collapse: collapse; font-size: .8125rem; }
    .cs-lines th { padding: .5rem .75rem; text-align: left; font-size: .6875rem; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; color: rgb(100 116 139); background: rgb(248 250 252); border-bottom: 1px solid rgb(226 232 240); white-space: nowrap; }
    .cs-lines td { padding: .5rem .75rem; vertical-align: top; border-top: 1px solid rgb(241 245 249); }
    .cs-lines tbody tr:first-child td { border-top: 0; }
    .cs-lines .cs-num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .cs-lines .cs-mid { text-align: center; }
    .cs-lines .cs-doc { font-weight: 600; white-space: nowrap; }
    .cs-lines .cs-sub { display: block; font-weight: 400; color: rgb(100 116 139); font-size: .75rem; }
    .cs-lines .cs-note { color: rgb(100 116 139); font-size: .75rem; min-width: 16rem; }
    .cs-lines .cs-type { display: inline-block; padding: .0625rem .5rem; border-radius: 9999px; border: 1px solid rgb(203 213 225); font-size: .6875rem; font-weight: 600; white-space: nowrap; }
    .cs-lines .cs-yes { font-weight: 600; color: rgb(21 128 61); }
    .cs-lines .cs-no { color: rgb(148 163 184); }
    .cs-lines .cs-off td { color: rgb(148 163 184); }
    .cs-lines tfoot td { font-weight: 700; border-top: 2px solid rgb(226 232 240); background: rgb(248 250 252); }
    .cs-empty { padding: .75rem; color: rgb(100 116 139); font-size: .8125rem; }
    .dark .cs-wrap { border-color: rgb(51 65 85); background: transparent; }
    .dark .cs-lines th, .dark .cs-lines tfoot td { background: rgb(30 41 59); color: rgb(148 163 184); border-color: rgb(51 65 85); }
    .dark .cs-lines tfoot td { color: rgb(226 232 240); }
    .dark .cs-lines td { border-color: rgb(51 65 85); }
    .dark .cs-lines .cs-type { border-color: rgb(71 85 105); }
    .dark .cs-lines .cs-yes { color: rgb(74 222 128); }
</style>

<div class="cs-wrap">
    @if ($lines->isEmpty())
        <div class="cs-empty">No lines.</div>
    @else
        <table class="cs-lines">
            <thead>
                <tr>
                    <th class="cs-num">No.</th>
                    <th>CSN</th>
                    <th>Type</th>
                    <th>Driver</th>
                    <th>How it is worked out</th>
                    <th class="cs-mid">Eligible</th>
                    <th class="cs-mid">Hidden</th>
                    <th class="cs-mid">Carry fwd</th>
                    <th class="cs-num">Amount (RM)</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $i => $line)
                    {{-- a line of a voided order stays, grey (user, 10 Dec 2026) --}}
                    <tr @class(['cs-off' => ! $line->is_eligible || $line->is_hidden || $line->voided_at])>
                        <td class="cs-num">{{ $i + 1 }}</td>
                        <td class="cs-doc">
                            @if ($csnUrl = \App\Support\CsnLink::url($line->consignmentNote))<a href="{{ $csnUrl }}" class="og-csn-link">{{ $line->consignmentNote->number }}</a>@else{{ $line->consignmentNote?->number ?? '—' }}@endif @if ($line->voided_at)<span style="display:inline-block;margin-left:.35rem;padding:0 .4rem;border-radius:999px;border:1px solid rgb(203 213 225);font-size:.68rem;font-weight:600;color:rgb(100 116 139)">Void</span>@endif
                        </td>
                        <td><span class="cs-type">{{ $typeLabels[$line->line_type] ?? ucfirst((string) $line->line_type) }}</span></td>
                        <td>{{ $line->driver?->name ?? '—' }}</td>
                        <td class="cs-note">{{ $line->notes ?: '—' }}</td>
                        <td class="cs-mid">{!! $flag((bool) $line->is_eligible) !!}</td>
                        <td class="cs-mid">{!! $flag((bool) $line->is_hidden) !!}</td>
                        <td class="cs-mid">{!! $flag((bool) $line->is_carry_forward) !!}</td>
                        <td class="cs-num">{{ number_format((float) $line->amount, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="8" class="cs-num">Total of {{ $lines->count() }} line(s)</td>
                    <td class="cs-num">{{ number_format((float) $lines->sum('amount'), 2) }}</td>
                </tr>
            </tfoot>
        </table>
    @endif
</div>
