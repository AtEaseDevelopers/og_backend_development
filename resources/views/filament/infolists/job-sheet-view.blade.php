@php
    $header = $header ?? [];
    $stepper = $stepper ?? [];
    $tracking = $tracking ?? [];
    $information = $information ?? [];
    $assignment = $assignment ?? [];
    $summary = $summary ?? [];
    $groupedTasks = $grouped_tasks ?? [];
    $driverOptions = $driver_options ?? [];
    $lorryOptions = $lorry_options ?? [];
    $listUrl = $list_url ?? '#';
    $transfer = $transfer ?? [];

    $display = fn ($value): string => filled($value) ? (string) $value : '—';
@endphp

<div class="jsv-view">
    @include('filament.infolists.partials.job-sheet-context', [
        'stepper' => $stepper,
        'tracking' => $tracking,
        'information' => $information,
        'assignment' => $assignment,
        'summary' => $summary,
        'driver_options' => $driverOptions,
        'lorry_options' => $lorryOptions,
        'read_only' => false,
    ])

    {{-- transfer job sheets (client's BA, 3 Nov 2026): a transfer sheet shows its origin; a main sheet the sheets opened from it --}}
    @if ($transfer['is_transfer'] ?? false)
        <div class="jsv-card">
            <div class="jsv-card-title">Transfer job · code {{ $transfer['code'] ?? '—' }}</div>
            <div style="font-size:.85rem">
                @if ($transfer['origin'] ?? null)
                    Opened from <a href="{{ $transfer['origin']['url'] }}" wire:navigate class="jsv-action-link">{{ $transfer['origin']['number'] }}</a>
                    (main lorry {{ $display($transfer['origin']['lorry'] ?? null) }}).
                @endif
                @if ($transfer['unassigned'] ?? false)
                    <strong>Unassigned</strong> · use <em>Assign job</em> to give every leg on it to a lorry and driver.
                @endif
            </div>
        </div>
    @elseif (($transfer['sheets'] ?? []) !== [])
        <div class="jsv-card">
            <div class="jsv-card-title">Transfer jobs opened from this trip</div>
            <div class="jsv-table-wrap">
                <table class="jsv-table">
                    <thead><tr><th>Job</th><th>Code</th><th>Legs</th><th>Lorry</th><th>Driver</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($transfer['sheets'] as $sheet)
                            <tr>
                                <td><a href="{{ $sheet['url'] }}" wire:navigate class="jsv-action-link">{{ $sheet['number'] }}</a></td>
                                <td>{{ $sheet['code'] }}</td>
                                <td>{{ $sheet['legs'] }}</td>
                                <td>{{ $display($sheet['lorry']) }}</td>
                                <td>{{ $display($sheet['driver']) }}</td>
                                <td>{{ $sheet['status'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Grouped tasks --}}
    <div class="jsv-card">
        <div class="jsv-card-title">Grouped Tasks</div>

        @forelse ($groupedTasks as $group)
            <div class="jsv-task-group">
                <div class="jsv-task-group-header">
                    <span class="jsv-task-group-code">{{ $group['code'] ?? '—' }}</span>
                    <span class="jsv-task-group-type">{{ $group['type'] ?? 'DELIVERY' }}</span>
                    <span class="jsv-task-group-meta">STATE: {{ $group['state'] ?? '—' }}</span>
                    <span class="jsv-task-group-meta">POSTCODE: {{ $group['postcode'] ?? '—' }}</span>
                    <span class="jsv-task-group-count">{{ ($group['csn_count'] ?? 0) }} CSNs • {{ ($group['do_count'] ?? 0) }} DOs</span>
                </div>
                <div class="jsv-table-wrap">
                    <table class="jsv-table">
                        <thead>
                            <tr>
                                <th>CSN / DO Ref</th>
                                <th>Task type</th>
                                <th>Customer</th>
                                <th>Area</th>
                                <th>Transfer Allocation</th>
                                <th>Driver / Lorry</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($group['rows'] ?? [] as $row)
                                <tr>
                                    <td>
                                        <div class="jsv-table-primary">@if (filled($row['csn_url'] ?? null) && filled($row['csn_number'] ?? null))<a href="{{ $row['csn_url'] }}" class="og-csn-link">{{ $row['csn_number'] }}</a>@else{{ $display($row['csn_number'] ?? null) }}@endif</div>
                                        <div class="jsv-table-secondary">{{ $display($row['do_number'] ?? null) }}</div>
                                    </td>
                                    <td>
                                        @if ($row['task_type'] ?? null)
                                            <span class="jsv-task-type jsv-task-type-{{ $row['task_type']['key'] }}">{{ $row['task_type']['label'] }}</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>{{ $display($row['customer'] ?? null) }}</td>
                                    <td>{{ $display($row['destination'] ?? null) }}</td>
                                    <td>{{ $display($row['transfer_allocation'] ?? null) }}</td>
                                    <td>{{ $display($row['driver_lorry'] ?? null) }}</td>
                                    <td>
                                        @if ($row['do_url'] ?? null)
                                            <a href="{{ $row['do_url'] }}" wire:navigate class="jsv-action-link" title="View delivery order">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>
                                            </a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @empty
            <div class="jsv-empty">No tasks assigned to this job yet.</div>
        @endforelse
    </div>

    @php $driverApp = $driver_app ?? ['validations' => [], 'proofs' => []]; @endphp
    @if (! empty($driverApp['validations']) || ! empty($driverApp['proofs']))
        <div class="jsv-card">
            <div class="jsv-card-title">Driver App Records</div>

            @if (! empty($driverApp['validations']))
                <div class="jsv-table-wrap">
                    <table class="jsv-table">
                        <thead>
                            <tr>
                                <th>Barcode validation</th>
                                <th>Driver</th>
                                <th>Result</th>
                                <th>Scanned</th>
                                <th>Missing</th>
                                <th>Extra</th>
                                <th>Unauthorized</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($driverApp['validations'] as $row)
                                <tr>
                                    <td>{{ $display($row['at']) }}</td>
                                    <td>{{ $display($row['driver']) }}</td>
                                    <td style="color: {{ $row['complete'] ? '#15803d' : '#b45309' }}; font-weight: 600;">{{ $row['result'] }}</td>
                                    <td>{{ $row['scanned'] }}</td>
                                    <td>{{ $display($row['missing']) }}</td>
                                    <td>{{ $display($row['extra']) }}</td>
                                    <td>{{ $display($row['unauthorized']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if (! empty($driverApp['proofs']))
                <div class="jsv-table-wrap" style="margin-top: 1rem;">
                    <table class="jsv-table">
                        <thead>
                            <tr>
                                <th>Pickup / handover</th>
                                <th>DO</th>
                                <th>Driver</th>
                                <th>Handed over to</th>
                                <th>GPS</th>
                                <th>Photos</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($driverApp['proofs'] as $row)
                                <tr>
                                    <td>{{ $row['type'] }} · {{ $display($row['at']) }}</td>
                                    <td>{{ $display($row['do_number']) }}</td>
                                    <td>{{ $display($row['driver']) }}</td>
                                    <td>{{ $display($row['handover_to']) }}</td>
                                    <td>{{ $display($row['gps']) }}</td>
                                    <td>
                                        @forelse ($row['photos'] as $i => $url)
                                            <a href="{{ $url }}" target="_blank" class="jsv-action-link">Photo {{ $i + 1 }}</a>
                                        @empty
                                            —
                                        @endforelse
                                    </td>
                                    <td>{{ $display($row['remarks']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    {{-- Sticky footer --}}
    <div class="jsv-footer">
        <div class="jsv-footer-left">
            <strong>{{ $display($header['number'] ?? null) }}</strong>
            <span>{{ strtoupper($display($header['status_label'] ?? null)) }} STATUS</span>
        </div>
        <div class="jsv-footer-center">
            <span>{{ $summary['route_groups'] ?? 0 }} Route Groups</span>
            <span>{{ $summary['subsheets'] ?? 0 }} Subsheets</span>
            <span>{{ $summary['csns'] ?? 0 }} CSNs</span>
            <span>{{ $summary['dos'] ?? 0 }} DOs</span>
        </div>
        <div class="jsv-footer-actions">
            <a href="{{ $listUrl }}" wire:navigate class="jsv-btn jsv-btn-secondary">Back to Listing</a>
            @if ($assignment['editable'] ?? false)
                <button type="button" wire:click="saveDraft" class="jsv-btn jsv-btn-primary">Save Draft</button>
            @endif
        </div>
    </div>
</div>
