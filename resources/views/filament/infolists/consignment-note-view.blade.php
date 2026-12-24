@php
    $summary = $summary ?? [];
    $consignor = $consignor ?? [];
    $consignee = $consignee ?? [];
    $charges = $charges ?? [];
    $goods = $goods ?? [];
    $delivery = $delivery ?? [];
    $trail = $trail ?? [];
    $returns = $returns ?? [];
    $task = $task ?? [];

    $display = fn ($value): string => filled($value) ? (string) $value : '—';
    $money = fn ($value): string => 'RM '.number_format((float) ($value ?? 0), 2);
@endphp

{{-- The CSN page, kept to what is looked up (client, 26 Nov 2026: the same details showed twice and too much to read).
     Summary · Consignor | Consignee · Lorry & driver · Goods & charges · Delivery segments. No quotation, job no.,
     reference no., tax description or traceability; each value shows once. --}}
<style>
    /* an icon beside a label / title (client, 26 Nov 2026), so a field is found without reading */
    .csn-view .csn-ico { display: inline-block; width: .95rem; height: .95rem; vertical-align: -.15rem; margin-right: .3rem; color: rgb(100 116 139); }
    .csn-view .csn-ico-title { width: 1.1rem; height: 1.1rem; color: rgb(37 99 235); }
    /* the driver and the attendant a bit bigger than the rest of the row (user, 2 Dec 2026) */
    .fi-resource-consignment-notes.fi-resource-view-record-page .csn-view .csn-table td.csn-people { font-size: 1.05rem; font-weight: 600; }
    .fi-resource-consignment-notes.fi-resource-view-record-page .csn-view .csn-table td.csn-people .csn-label { font-size: .95rem; }
    /* the job is a link to Job Management (user, 25 Dec 2026): shown as a link, so it is seen that it can be clicked */
    .csn-view a.csn-job-link { color: rgb(37 99 235); text-decoration: underline; text-underline-offset: 2px; }
    .dark .csn-view a.csn-job-link { color: rgb(96 165 250); }
</style>
<div class="csn-view space-y-4 text-sm">
    <div class="csn-card csn-card-compact">
        <div class="csn-card-title" style="display:flex;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
            <span><x-filament::icon icon="heroicon-o-document-text" class="csn-ico csn-ico-title" />{{ $display($task['number'] ?? null) }}</span>
            <span style="display:flex;gap:.35rem;flex-wrap:wrap;font-weight:500">
                {{-- status, payment term and payment as coloured badges in plain text (not the code font) --}}
                @foreach ($summary['tags'] ?? [] as $tag)
                    <x-filament::badge :color="$tag['color']" size="md" :tooltip="$tag['title']">{{ $tag['title'] }}: {{ $tag['label'] }}</x-filament::badge>
                @endforeach
            </span>
        </div>
        <div class="csn-grid-4">
            <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-calendar-days" class="csn-ico" />CSN date</div><div class="csn-value">{{ $display($summary['issued_at'] ?? null) }}</div></div>
            <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-truck" class="csn-ico" />Pickup date</div><div class="csn-value">{{ $display($summary['pickup_date'] ?? null) }}</div></div>
            <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-document-text" class="csn-ico" />Customer DO no.</div><div class="csn-value">{{ $display($summary['do_number'] ?? null) }}</div></div>
            <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-map-pin" class="csn-ico" />Route</div><div class="csn-value">{{ $display($summary['route'] ?? null) }}</div></div>
            <div class="csn-field csn-span-2"><div class="csn-label"><x-filament::icon icon="heroicon-m-user" class="csn-ico" />Customer</div><div class="csn-value">{{ $display($summary['customer'] ?? null) }}@if (filled($summary['customer_phone'] ?? null)) · {{ $summary['customer_phone'] }}@endif</div></div>
            {{-- the CSN no. and the Order form no. side by side under Customer DO no. and Route (client, 18 Dec 2026) --}}
            <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-document-text" class="csn-ico" />CSN no.</div><div class="csn-value">{{ $display($task['number'] ?? null) }}</div></div>
            <div class="csn-field">
                <div class="csn-label"><x-filament::icon icon="heroicon-m-shopping-bag" class="csn-ico" />Order form no.</div>
                <div class="csn-value">@if ($summary['order_url'] ?? null)<a href="{{ $summary['order_url'] }}" class="csn-trace-link">{{ $summary['order'] }}</a>@else — @endif</div>
            </div>
            @if (($charges['other_do_numbers'] ?? []) !== [])
                <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-document-duplicate" class="csn-ico" />Other DO no.</div><div class="csn-value">{{ implode(', ', $charges['other_do_numbers']) }}</div></div>
            @endif
            @if (filled($summary['admin_notes'] ?? null))
                <div class="csn-field csn-span-2"><div class="csn-label"><x-filament::icon icon="heroicon-m-pencil-square" class="csn-ico" />Admin notes</div><div class="csn-value whitespace-pre-line">{{ $summary['admin_notes'] }}</div></div>
            @endif
            @if (filled($summary['remarks'] ?? null))
                <div class="csn-field csn-span-2"><div class="csn-label"><x-filament::icon icon="heroicon-m-chat-bubble-left-ellipsis" class="csn-ico" />Remark</div><div class="csn-value whitespace-pre-line">{{ $summary['remarks'] }}</div></div>
            @endif
        </div>
    </div>

    <div class="csn-grid-2 csn-grid-pair">
        <div class="csn-card csn-card-compact">
            <div class="csn-card-title"><x-filament::icon icon="heroicon-o-arrow-up-on-square" class="csn-ico csn-ico-title" />Consignor</div>
            <div class="csn-field-stack">
                <div class="csn-field"><div class="csn-value font-semibold">{{ $display($consignor['name'] ?? null) }}</div></div>
                <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-map-pin" class="csn-ico" />Address</div><div class="csn-value whitespace-pre-line">{{ $display($consignor['address'] ?? null) }}</div></div>
                <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-map-pin" class="csn-ico" />City</div><div class="csn-value">{{ $display(\App\Support\OrderListingData::cityLabel($consignor['address'] ?? null)) }}</div></div>
                <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-phone" class="csn-ico" />Phone</div><div class="csn-value">{{ $display($consignor['phone'] ?? null) }}</div></div>
            </div>
        </div>
        <div class="csn-card csn-card-compact">
            <div class="csn-card-title"><x-filament::icon icon="heroicon-o-arrow-down-on-square" class="csn-ico csn-ico-title" />Consignee</div>
            <div class="csn-field-stack">
                <div class="csn-field"><div class="csn-value font-semibold">{{ $display($consignee['name'] ?? null) }}</div></div>
                <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-map-pin" class="csn-ico" />Address</div><div class="csn-value whitespace-pre-line">{{ $display($consignee['address'] ?? null) }}</div></div>
                <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-map-pin" class="csn-ico" />City</div><div class="csn-value">{{ $display(\App\Support\OrderListingData::cityLabel($consignee['address'] ?? null) ?: ($consignee['city'] ?? null)) }}</div></div>
                <div class="csn-field"><div class="csn-label"><x-filament::icon icon="heroicon-m-phone" class="csn-ico" />PIC · phone</div><div class="csn-value">{{ $display(trim(($consignee['pic'] ?? '').(filled($consignee['phone'] ?? null) ? ' · '.$consignee['phone'] : ''), ' ·')) }}</div></div>
            </div>
        </div>
    </div>

    {{-- who carries it (client, 26 Nov 2026): lorry no., driver and attendant with their phones --}}
    <div class="csn-card csn-card-compact">
        <div class="csn-card-title" style="display:flex;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
            <span><x-filament::icon icon="heroicon-o-truck" class="csn-ico csn-ico-title" />Lorry &amp; driver</span>
            {{-- Assign to Lorry and Add Subsheets are at the top of the page (not repeated here) --}}
        </div>
        @if ($delivery === [])
            <div class="csn-empty-state">Not on a lorry yet. Use Assign to Lorry above.</div>
        @else
            <div class="overflow-x-auto">
                <table class="csn-table">
                    <thead><tr><th>Delivery</th><th>Lorry no.</th><th>Driver</th><th>Attendant</th><th>Job</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($delivery as $row)
                            <tr>
                                <td>{{ $row['leg'] }}</td>
                                <td class="font-semibold">{{ $display($row['lorry']) }}</td>
                                <td class="csn-people"><x-filament::icon icon="heroicon-m-user" class="csn-ico" />{{ $display($row['driver']) }}@if (filled($row['driver_phone']))<div class="csn-label" style="text-transform:none">{{ $row['driver_phone'] }}</div>@endif</td>
                                <td class="csn-people"><x-filament::icon icon="heroicon-m-user-plus" class="csn-ico" />{{ $display($row['attendant']) }}@if (filled($row['attendant_phone']))<div class="csn-label" style="text-transform:none">{{ $row['attendant_phone'] }}</div>@endif</td>
                                <td>@if (filled($row['job_url'] ?? null) && filled($row['job_sheet']))<a href="{{ $row['job_url'] }}" class="csn-job-link">{{ $row['job_sheet'] }}</a>@else{{ $display($row['job_sheet']) }}@endif</td>
                                <td>{{ $display($row['status']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    {{-- a failed delivery's way back out (client, 6 Dec 2026): who sent it before, who received it back, who took it next --}}
    @if ($trail !== [])
        <div class="csn-card csn-card-compact">
            <div class="csn-card-title"><x-filament::icon icon="heroicon-o-arrow-path" class="csn-ico csn-ico-title" />Failed delivery trail</div>
            <div class="overflow-x-auto">
                <table class="csn-table">
                    <thead><tr><th>Date</th><th>What happened</th><th>Details</th><th>By</th></tr></thead>
                    <tbody>
                        @foreach ($trail as $row)
                            <tr>
                                <td class="whitespace-nowrap">{{ $row['at'] }}</td>
                                <td><x-filament::badge :color="$row['tone']" size="md">{{ $row['event'] }}</x-filament::badge></td>
                                <td>{{ $display($row['detail']) }}</td>
                                <td>{{ $display($row['by']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="csn-card csn-card-compact">
        <div class="csn-card-title"><x-filament::icon icon="heroicon-o-cube" class="csn-ico csn-ico-title" />Goods &amp; charges</div>
        @if (($charges['stops'] ?? []) !== [])
            <table class="csn-table" style="width:100%;margin-bottom:.75rem">
                <thead><tr><th>#</th><th>Stop</th><th>Location</th><th>DO no.</th></tr></thead>
                <tbody>
                    @foreach ($charges['stops'] as $n => $stop)
                        <tr><td>{{ $n + 1 }}</td><td>{{ \App\Support\OrderStops::label($stop) }}@if (filled($stop['name'] ?? null))<div class="font-semibold">{{ $stop['name'] }}</div>@endif</td><td style="white-space:pre-line">{{ $display($stop['location'] ?? null) }}@if (filled($stop['to_area'] ?? null))<div>To area: {{ $stop['to_area'] }}</div>@endif @if (filled($stop['pic_name'] ?? null) || filled($stop['pic_phone'] ?? null))<div>{{ trim(($stop['pic_name'] ?? '').(filled($stop['pic_phone'] ?? null) ? ' · '.$stop['pic_phone'] : ''), ' ·') }}</div>@endif</td><td>{{ $display($stop['do_number'] ?? null) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        <div class="overflow-x-auto">
            <table class="csn-table">
                <thead><tr><th>Item</th><th class="text-right">Qty</th><th class="text-right">Unit price</th><th class="text-right">Amount</th></tr></thead>
                <tbody>
                    @forelse ($goods as $line)
                        <tr>
                            <td>{{ $line['item'] }}</td>
                            <td class="text-right whitespace-nowrap">{{ $line['qty'] }} {{ $line['uom'] }}</td>
                            <td class="text-right whitespace-nowrap">{{ $money($line['unit']) }}</td>
                            <td class="text-right whitespace-nowrap">{{ $money($line['total']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">No goods.</td></tr>
                    @endforelse
                    <tr><td colspan="3" class="text-right">Sub total</td><td class="text-right whitespace-nowrap">{{ $money($charges['subtotal'] ?? 0) }}</td></tr>
                    @if ((float) ($charges['tax_amount'] ?? 0) > 0)
                        <tr><td colspan="3" class="text-right">SST {{ filled($charges['tax_rate'] ?? null) ? number_format((float) $charges['tax_rate'], 0).'%' : '' }}</td><td class="text-right whitespace-nowrap">{{ $money($charges['tax_amount']) }}</td></tr>
                    @endif
                    <tr><td colspan="3" class="text-right font-semibold">Total</td><td class="text-right whitespace-nowrap font-semibold">{{ $money($charges['total_amount'] ?? 0) }}</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    {{-- goods given back to the customer (client, 6 Dec 2026): each slip, and the Credit Note issued from it --}}
    @if ($returns !== [])
        <div class="csn-card csn-card-compact">
            <div class="csn-card-title"><x-filament::icon icon="heroicon-o-arrow-uturn-left" class="csn-ico csn-ico-title" />Goods return</div>
            <div class="overflow-x-auto">
                <table class="csn-table">
                    <thead><tr><th>Slip no.</th><th>Date</th><th>Items returned</th><th>Reason</th><th>Collected by</th><th>Credit note</th></tr></thead>
                    <tbody>
                        @foreach ($returns as $row)
                            <tr>
                                <td class="whitespace-nowrap">@if ($row['pdf_url'])<a href="{{ $row['pdf_url'] }}" target="_blank" class="csn-trace-link">{{ $row['number'] }}</a>@else{{ $row['number'] }}@endif</td>
                                <td class="whitespace-nowrap">{{ $display($row['date']) }}</td>
                                <td>{{ $display($row['items']) }}</td>
                                <td>{{ $display($row['reason']) }}</td>
                                <td>{{ $display($row['collected_by']) }}</td>
                                <td>
                                    @if ($row['credit'])
                                        @if ($row['credit']['pdf_url'])<a href="{{ $row['credit']['pdf_url'] }}" target="_blank" class="csn-trace-link">{{ $row['credit']['number'] }}</a>@else{{ $row['credit']['number'] }}@endif
                                        · {{ $money($row['credit']['total']) }}
                                        <div class="csn-label" style="text-transform:none">{{ implode(' · ', array_filter(['Invoice '.$row['credit']['invoice'], $row['credit']['einvoice'], $row['credit']['refund']])) }}</div>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
    {{-- no Commission card (client, 18 Dec 2026: what a driver earns is shown on the Commission pages only) --}}
</div>
