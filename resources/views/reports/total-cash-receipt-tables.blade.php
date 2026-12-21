{{-- Daily Total Cash Receipt Report (client, via user 22 Dec 2026): the page and the PDF share these tables --}}
@php
    $rm = fn ($value) => (float) $value != 0.0 ? number_format((float) $value, 2) : '-';
    $columns = $data['columns'];
@endphp
<div class="tcr-title">1. CASH BILLS (by branch)</div>
<table class="tcr">
    <thead>
        <tr><th>Branch</th><th class="num">Bills</th>@foreach ($columns as $label)<th class="num">{{ $label }}</th>@endforeach<th class="num">Total</th></tr>
    </thead>
    <tbody>
        @forelse ($data['bills'] as $row)
            <tr><td>{{ $row['label'] }}</td><td class="num">{{ $row['count'] }}</td>@foreach ($columns as $key => $label)<td class="num">{{ $rm($row[$key]) }}</td>@endforeach<td class="num">{{ $rm($row['total']) }}</td></tr>
        @empty
            <tr><td colspan="{{ count($columns) + 3 }}">No Cash Bill payment received.</td></tr>
        @endforelse
        <tr class="sum"><td>Total</td><td class="num">{{ $data['bills_total']['count'] }}</td>@foreach ($columns as $key => $label)<td class="num">{{ $rm($data['bills_total'][$key]) }}</td>@endforeach<td class="num">{{ $rm($data['bills_total']['total']) }}</td></tr>
    </tbody>
</table>

<div class="tcr-title">2. COD HAND-INS (by lorry)</div>
<table class="tcr">
    <thead>
        <tr><th>Lorry no.</th><th>Driver</th><th class="num">CSNs</th>@foreach ($columns as $label)<th class="num">{{ $label }}</th>@endforeach<th class="num">Total</th></tr>
    </thead>
    <tbody>
        @forelse ($data['cod'] as $row)
            <tr><td>{{ $row['label'] }}</td><td>{{ $row['driver'] ?: '—' }}</td><td class="num">{{ $row['count'] }}</td>@foreach ($columns as $key => $label)<td class="num">{{ $rm($row[$key]) }}</td>@endforeach<td class="num">{{ $rm($row['total']) }}</td></tr>
        @empty
            <tr><td colspan="{{ count($columns) + 4 }}">No COD hand-in received.</td></tr>
        @endforelse
        <tr class="sum"><td colspan="2">Total</td><td class="num">{{ $data['cod_total']['count'] }}</td>@foreach ($columns as $key => $label)<td class="num">{{ $rm($data['cod_total'][$key]) }}</td>@endforeach<td class="num">{{ $rm($data['cod_total']['total']) }}</td></tr>
    </tbody>
</table>

<div class="tcr-title">3. SUMMARY</div>
<table class="tcr tcr-summary">
    <thead>
        <tr><th></th>@foreach ($columns as $label)<th class="num">{{ $label }}</th>@endforeach<th class="num">Total</th></tr>
    </thead>
    <tbody>
        @foreach ($data['summary'] as $row)
            <tr><td>{{ $row['label'] }}</td>@foreach ($columns as $key => $label)<td class="num">{{ $rm($row[$key]) }}</td>@endforeach<td class="num">{{ $rm($row['total']) }}</td></tr>
        @endforeach
        <tr class="sum grand"><td>TOTAL RECEIVED</td>@foreach ($columns as $key => $label)<td class="num">{{ $rm($data['grand'][$key]) }}</td>@endforeach<td class="num">{{ $rm($data['grand']['total']) }}</td></tr>
    </tbody>
</table>
