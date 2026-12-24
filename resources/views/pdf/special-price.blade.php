<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Special price · {{ $customer->code }}</title>
    {{-- the customer's special prices as a PDF (user, 26 Nov 2026), beside the Excel export: the rows of the customer
         page's Special price tab, grouped by product type --}}
    @include('pdf.partials.common')
    <style>
        @page { margin: 26px 28px 40px; }
        body { font-size: 10px; }
        .head { width: 100%; border-bottom: 3px solid #000; padding-bottom: 6px; margin-bottom: 10px; }
        .head td { vertical-align: top; }
        .company { font-size: 15px; font-weight: bold; }
        .small { font-size: 9.5px; line-height: 1.35; }
        .doc-title { font-size: 17px; font-weight: bold; text-align: right; }
        .meta { width: 100%; margin-bottom: 10px; }
        .meta td { padding: 1px 0; vertical-align: top; }
        .k { width: 105px; font-weight: bold; font-size: 9.5px; text-transform: uppercase; }
        h3 { font-size: 11px; margin: 12px 0 4px; text-transform: uppercase; }
        table.items td { font-size: 9.5px; }
        .muted { color: #555; font-size: 8.5px; }
        .note { margin-top: 10px; font-size: 9px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $company?->name ?? $branch?->company_name ?? 'O&G Transport' }}</div>
                <div class="small">
                    @if ($company?->brn ?? $branch?->company_no)({{ $company?->brn ?? $branch?->company_no }})<br>@endif
                    @if ($branch?->address){!! nl2br(e($branch->address)) !!}@endif
                </div>
            </td>
            <td><div class="doc-title">SPECIAL PRICE</div></td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td style="width:60%">
                <table>
                    <tr><td class="k">Customer</td><td><strong>{{ $customer->company_name }}</strong></td></tr>
                    <tr><td class="k">Debtor code</td><td>{{ $customer->code }}</td></tr>
                    @if ($customer->address)<tr><td class="k">Address</td><td>{!! nl2br(e($customer->fullAddress())) !!}</td></tr>@endif
                </table>
            </td>
            <td>
                <table>
                    <tr><td class="k">Printed</td><td>{{ now()->format('d/m/Y') }}</td></tr>
                    <tr><td class="k">Price rows</td><td>{{ count($rows) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @foreach (collect($rows)->groupBy('category_label') as $label => $group)
        <h3>{{ $label }} · {{ count($group) }} price {{ \Illuminate\Support\Str::plural('row', count($group)) }}</h3>
        <table class="items">
            <thead>
                <tr>
                    <th style="width:28%">Product</th>
                    <th style="width:15%">Drop-off location</th>
                    <th style="width:9%">Drop-off type</th>
                    <th style="width:16%">Quantity → price per unit</th>
                    <th style="width:15%">Minimum charge</th>
                    <th style="width:9%">Effective</th>
                    <th style="width:8%">From</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($group as $row)
                    <tr>
                        <td>{{ $row['product'] }}</td>
                        <td>
                            {{ $row['location'] ?? '—' }}
                            @if (filled($row['pickup_location'] ?? null))<div class="muted">Pick-up: {{ $row['pickup_location'] }}</div>@endif
                        </td>
                        <td>{{ $row['drop_off'] }}</td>
                        <td>@foreach ($row['ranges'] as $line)<div>{{ $line }}</div>@endforeach</td>
                        <td>@forelse ($row['minimums'] as $line)<div>{{ $line }}</div>@empty — @endforelse</td>
                        <td>{{ $row['effective'] ?? '—' }}</td>
                        <td>{{ $row['from'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    <div class="note">These prices are used instead of the default price list when this customer is selected.</div>
</body>
</html>
