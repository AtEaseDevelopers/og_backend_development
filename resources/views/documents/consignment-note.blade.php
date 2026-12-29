@php
    $letterhead = $letterhead ?? [];
    $meta = $meta ?? [];
    $billTo = $bill_to ?? [];
    $consignor = $consignor ?? [];
    $consignees = $consignees ?? [];
    $consignors = $consignors ?? [];
    $route = $route ?? [];
    $lines = $lines ?? [];
    $additionalCharges = $additional_charges ?? [];
    $footer = $footer ?? [];
    $forPdf = $forPdf ?? false;
    $documentTitle = $document_title ?? 'Consignment Note';
    // two layouts (client, 6 Nov 2026): "stack" — the consignees at the bottom; "side" — each consignee beside the
    // consignor in a tall box to chop and sign
    $layout = ($layout ?? 'stack') === 'side' ? 'side' : 'stack';

    // every address in exactly three lines (client, 13 Nov 2026)
    $nl = fn (?string $value): string => \App\Support\AddressLines::threeHtml($value, 44);
    // the barcode of the document number (user, 30 Oct 2026) — scanned into the system's search fields
    $qr = \App\Support\BarcodeImage::code128DataUri($meta['qr_value'] ?? ($meta['number'] ?? null));
    $consigneeList = $consignees ?: [['name' => '—', 'address' => null, 'contact' => null, 'do_number' => null]];
    $consignorList = $consignors ?: [['name' => '—', 'address' => null, 'contact' => null, 'do_number' => null]];

    // the consignor: Name, Address, Tel / PIC (client, 16 Nov 2026)
    $consignorBox = function (array $party, int $n, int $count) use ($nl) {
        $out = '<div class="csn-doc-label">Consignor'.($count > 1 ? ' '.$n : '').':</div>';
        $out .= '<div class="csn-doc-party-name">'.e($party['name'] ?? '—').'</div>';
        if (($party['pickups'] ?? []) !== []) {
            $out .= '<table class="csn-doc-pickups">';
            foreach ($party['pickups'] as $i => $pickup) {
                $out .= '<tr><td class="csn-doc-pickup-no">Pick-up '.($i + 1).'</td><td class="csn-doc-pickup-addr">'.$nl($pickup['address'] ?? null)
                    .(filled($pickup['do_number'] ?? null) ? ' <span class="csn-doc-pickup-do"><span class="csn-doc-label">D/O No:</span> '.e($pickup['do_number']).'</span>' : '').'</td></tr>';
            }
            $out .= '</table>';
        } else {
            $out .= '<div class="csn-doc-party-address">'.$nl($party['address'] ?? null).'</div>';
            if (filled($party['do_number'] ?? null)) {
                $out .= '<div><span class="csn-doc-label">D/O No:</span> '.e($party['do_number']).'</div>';
            }
        }
        if (filled($party['contact'] ?? null)) {
            $out .= '<div>'.e($party['contact']).'</div>';
        }

        return $out;
    };
    // the consignee: its D/O No. just above it, then Name, Address, Tel / PIC (client, 16 Nov 2026)
    $consigneeInfo = function (array $consignee, int $n, int $count) use ($nl) {
        $out = filled($consignee['do_number'] ?? null) ? '<div><span class="csn-doc-label">D/O No:</span> '.e($consignee['do_number']).'</div>' : '';
        $out .= '<div class="csn-doc-label">Consignee'.($count > 1 ? ' '.$n : '').':</div>';
        $out .= '<div class="csn-doc-party-name csn-doc-consignee-name">'.e($consignee['name'] ?? '—').'</div>';
        if (filled($consignee['collect_at'] ?? null)) {
            $out .= '<div><strong>'.e($consignee['collect_at']).'</strong></div>';
        }
        $out .= '<div class="csn-doc-party-address">'.$nl($consignee['address'] ?? null).'</div>';
        if (filled($consignee['contact'] ?? null)) {
            $out .= '<div>'.e($consignee['contact']).'</div>';
        }

        return $out;
    };
    // what the receiver writes: Name, NRIC, Date
    $signFields = '<div class="csn-doc-sign-field">Name : <span class="csn-doc-sign-blank"></span></div>'
        .'<div class="csn-doc-sign-field">NRIC : <span class="csn-doc-sign-blank"></span></div>'
        .'<div class="csn-doc-sign-field">Date : <span class="csn-doc-sign-blank"></span></div>';
    // the "consignee beside" layout keeps one box: the consignee, the room to chop & sign, then the fields
    $consigneeBox = fn (array $consignee, int $n, int $count) => $consigneeInfo($consignee, $n, $count)
        .'<div class="csn-doc-sign-area"><div class="csn-doc-sign-line"></div><div class="csn-doc-sign-note">Please Chop, Sign &amp; Return.</div>'.$signFields.'</div>';
@endphp

{{-- the client's CSN layout (user, 30 Oct 2026; client, 6 Nov 2026): the letterhead as the order form's, the payment
     (PAID / COD / CREDIT / TERM) left of the title; billing customer, items, remark, consignor, the route in large type,
     then every consignee with its chop & sign row (Name, NRIC, Date) --}}
{{-- at most 5 items on a page (client, 7 Nov 2026): the 6th item starts a new page that repeats the whole CSN with only
     that page's items in the table --}}
@php $allLines = $lines; $pages = array_chunk($allLines, 5) ?: [[]]; @endphp
@foreach ($pages as $pageIndex => $pageLines)
@php $lines = $pageLines; $itemOffset = $pageIndex * 5; $pageCharges = $loop->last ? $additionalCharges : []; @endphp
<div @class(['csn-document', 'csn-document--pdf' => $forPdf, 'csn-document--no-pricing', 'csn-document--side' => $layout === 'side']) @if ($pageIndex > 0) style="page-break-before: always" @endif>
    {{-- Letterhead as the order form's --}}
    <table class="lh-meta"><tr><td style="vertical-align:top">
        <div class="lh-name">{{ strtoupper($letterhead['company_name'] ?? 'O&G Transport') }}</div>
        <div class="lh-small">
            @if(filled($letterhead['reg_no'] ?? null))(REG NO. : {{ $letterhead['reg_no'] }} )<br>@endif
            @if(filled($letterhead['address'] ?? null)){{ strtoupper(str_replace("\n", ', ', $letterhead['address'])) }}<br>@endif
            @if(filled($letterhead['phone'] ?? null))Tel : {{ $letterhead['phone'] }}<br>@endif
            <table class="lh-meta"><tr>
                <td class="lh-small">@if(filled($letterhead['email'] ?? null))Email : {{ $letterhead['email'] }}@endif</td>
                <td class="lh-small">@if(filled($letterhead['sst_no'] ?? null))SST No. : {{ $letterhead['sst_no'] }}@endif</td>
            </tr></table>
        </div>
    </td><td class="lh-qr">@include('pdf.partials.cancellation-mark')@if (filled($copyLabel ?? null))<div class="lh-copy">{{ $copyLabel }}</div>@endif@if ($qr)<img src="{{ $qr }}" alt="Barcode {{ $meta['number'] ?? '' }}"><div class="lh-qr-text">{{ $meta['number'] ?? '' }}</div>@endif</td></tr></table>
    <div class="lh-rule"></div>
    {{-- the title at the left, the payment (PAID / COD / CREDIT / TERM) at the right (client, 7 Nov 2026) --}}
    <table class="lh-meta"><tr>
        <td class="lh-title" style="text-align:left">{{ strtoupper($documentTitle) }}</td>
        <td class="lh-title">{{ $meta['payment_label'] ?? '' }}</td>
    </tr></table>

    {{-- Billing customer (code + name, Reg. No., address, PIC, Tel, Email) and the document details --}}
    <table class="csn-doc-parties">
        <tr><th colspan="2" class="bt-heading">Billing Information</th></tr>
        <tr class="bt-body">
            <td class="csn-doc-party-col">
                @include('pdf.partials.bill-to', ['heading' => false, 'code' => $billTo['code'] ?? null, 'name' => $billTo['name'] ?? null, 'reg_no' => $billTo['reg_no'] ?? null, 'address' => $billTo['address'] ?? null, 'pic' => $billTo['pic'] ?? null, 'phone' => $billTo['phone'] ?? null, 'email' => $billTo['email'] ?? null])
            </td>
            <td class="csn-doc-meta-col">
                <table class="csn-doc-meta-table">
                    <tr><td class="csn-doc-meta-label">Date</td><td>{{ $meta['issued_at'] ?? '—' }}</td></tr>
                    <tr><td class="csn-doc-meta-label">Invoice No</td><td>{{ $meta['invoice_number'] ?? '—' }}</td></tr>
                    <tr><td class="csn-doc-meta-label">Job</td><td>{{ $meta['job_sheet_number'] ?? '—' }}</td></tr>
                    <tr><td class="csn-doc-meta-label">Lorry No</td><td>{{ $meta['lorry_number'] ?? '—' }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @if ($layout === 'stack')
        @include('documents.consignment-note-items', ['lines' => $lines, 'footer' => $footer, 'itemOffset' => $itemOffset, 'additionalCharges' => $pageCharges])
    @endif

    @if ($layout === 'stack')
        {{-- Consignor(s), the route in large type, then every consignee with its chop & sign box --}}
        <table class="csn-doc-consignees csn-doc-consignors">
            @foreach (array_chunk($consignorList, 2) as $pair)
                <tr>
                    @foreach ($pair as $party)
                        <td class="csn-doc-consignee-box csn-doc-consignor-box" @if (count($pair) === 1) colspan="2" @endif>{!! $consignorBox($party, $loop->parent->index * 2 + $loop->iteration, count($consignorList)) !!}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>

        {{-- each consignee (client, 16 Nov 2026): From area → To area, then one row — the consignee at the left with its
             D/O No. just above, the signature in the middle, Name / NRIC / Date at the right; a second consignee
             repeats the same block --}}
        @foreach ($consigneeList as $consignee)
            <div class="csn-doc-drop">
                <div class="csn-doc-route">
                    <span class="csn-doc-route-label">From Area:</span> {{ $route['from'] ?? '—' }}
                    <span class="csn-doc-route-arrow">&rarr;</span>
                    <span class="csn-doc-route-label">To Area:</span> {{ $consignee['to_area'] ?? ($route['to'] ?? '—') }}
                </div>
                <table class="csn-doc-consignees csn-doc-drop-row">
                    <tr>
                        <td class="csn-doc-consignee-box csn-doc-drop-party">{!! $consigneeInfo($consignee, $loop->iteration, count($consigneeList)) !!}</td>
                        <td class="csn-doc-consignee-box csn-doc-drop-sign">
                            <div class="csn-doc-drop-sign-room"></div>
                            <div class="csn-doc-sign-note">Please Chop, Sign &amp; Return.</div>
                        </td>
                        <td class="csn-doc-consignee-box csn-doc-drop-fields">{!! $signFields !!}</td>
                    </tr>
                </table>
            </div>
        @endforeach
    @else
        {{-- the route, then the consignor(s) at the left and the consignee(s) beside, tall enough to chop and sign --}}
        <div class="csn-doc-route">
            <span class="csn-doc-route-label">From Area:</span> {{ $route['from'] ?? '—' }}
            <span class="csn-doc-route-arrow">&rarr;</span>
            <span class="csn-doc-route-label">To Area:</span> {{ $route['to'] ?? '—' }}
        </div>

        {{-- one row per consignee (client, 7 Nov 2026): the consignor in the first row's left cell, the left cell of the
             next rows empty; the items and the remark come after --}}
        <table class="csn-doc-consignees csn-doc-side">
            @foreach ($consigneeList as $consignee)
                <tr>
                    <td class="csn-doc-consignee-box csn-doc-consignor-box csn-doc-side-left">
                        @if ($loop->first)
                            @foreach ($consignorList as $party)
                                <div class="csn-doc-side-party">{!! $consignorBox($party, $loop->iteration, count($consignorList)) !!}</div>
                            @endforeach
                        @endif
                    </td>
                    <td class="csn-doc-consignee-box csn-doc-side-right">{!! $consigneeBox($consignee, $loop->iteration, count($consigneeList)) !!}</td>
                </tr>
            @endforeach
        </table>

        @include('documents.consignment-note-items', ['lines' => $lines, 'footer' => $footer, 'itemOffset' => $itemOffset, 'additionalCharges' => $pageCharges])
    @endif
</div>
@endforeach
