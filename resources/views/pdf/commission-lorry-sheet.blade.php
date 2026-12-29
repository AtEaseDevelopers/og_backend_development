<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Commission {{ $batch->number }} - {{ $lorry }}</title>
    {{-- a lorry's page of a commission batch, for the directors (client, 28 Dec 2026); black only --}}
    @include('pdf.partials.common')
    <style>
        @page { margin: 30px 28px 38px 28px; }
        body { font-size: 10.5px; line-height: 1.35; color: #000; }
        .title { font-size: 16px; font-weight: bold; margin: 0 0 2px; }
        .sub { font-size: 12px; font-weight: bold; margin: 0 0 8px; }
        .head { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .head td { padding: 1px 0; vertical-align: top; }
        .head .k { font-weight: bold; }
        table.jobs { width: 100%; border-collapse: collapse; }
        table.jobs th { text-align: left; font-weight: bold; padding: 4px 5px; border: 1px solid #000; background: #f0f0f0; text-transform: uppercase; font-size: 9.5px; }
        table.jobs td { padding: 5px 5px; vertical-align: top; border: 1px solid #000; }
        table.jobs .num { text-align: right; white-space: nowrap; }
        table.jobs .c { text-align: center; white-space: nowrap; }
        table.jobs tfoot td { font-weight: bold; }
        .small { font-size: 9px; }
    </style>
</head>
<body>
    <div class="title">{{ $companyName }}</div>
    <div class="sub">COMMISSION BY LORRY</div>

    <table class="head">
        <tr>
            <td style="width:34%"><span class="k">Batch :</span> {{ $batch->number }} &nbsp; {{ $batch->month }}</td>
            <td style="width:26%"><span class="k">Lorry No :</span> {{ $lorry }}</td>
            <td><span class="k">Branch :</span> {{ $branch ?: '—' }}</td>
        </tr>
        <tr>
            <td colspan="2"><span class="k">Driver :</span> {{ $drivers ?: '—' }}</td>
            <td><span class="k">Printed :</span> {{ now()->format('d/m/Y H:i') }}</td>
        </tr>
    </table>

    <table class="jobs">
        <thead>
            <tr>
                <th class="c" style="width:4%">No</th>
                <th style="width:19%">Job No.</th>
                <th style="width:9%">Job Date</th>
                <th class="num">AC Amount</th>
                <th class="num">Expenses</th>
                <th class="num">Sales Amount</th>
                <th class="num">Master Cost</th>
                <th class="num">PSO</th>
                <th class="num">PSI</th>
                <th class="num">Lorry Income</th>
                <th class="num" style="width:10%">Adjustment</th>
                <th class="c">Return</th>
                <th class="num">System</th>
                <th class="num">Cost Adjustment</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td class="c">{{ $loop->iteration }}</td>
                    <td><strong>{{ $row['job'] }}</strong><br><span class="small">{{ $row['csns'] }} CSN(s) · {{ $row['drivers'] }}</span></td>
                    <td>{{ $row['date'] }}</td>
                    <td class="num">{{ number_format($row['ac'], 2) }}</td>
                    <td class="num">{{ number_format($row['expenses'], 2) }}</td>
                    <td class="num">{{ number_format($row['sales'], 2) }}</td>
                    <td class="num">{{ $row['master'] !== null ? number_format($row['master'], 2) : '' }}</td>
                    <td class="num">{{ $row['pso'] > 0 ? number_format($row['pso'], 2) : '' }}</td>
                    <td class="num">{{ $row['psi'] > 0 ? number_format($row['psi'], 2) : '' }}</td>
                    <td class="num">{{ number_format($row['income'], 2) }}</td>
                    {{-- the adjustment made (RM), else room to write one in --}}
                    <td class="num">{{ abs($row['adjustment']) >= 0.005 ? ($row['adjustment'] > 0 ? '+' : '-').number_format(abs($row['adjustment']), 2) : '' }}</td>
                    <td class="c">{{ $row['return'] }}</td>
                    <td class="num">{{ number_format($row['system'], 2) }}</td>
                    <td class="num">{{ number_format($row['cost'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3">{{ count($rows) }} job(s) · {{ $csnCount }} CSN(s)</td>
                <td class="num">{{ number_format($total['ac'], 2) }}</td>
                <td class="num">{{ number_format($total['expenses'], 2) }}</td>
                <td class="num">{{ number_format($total['sales'], 2) }}</td>
                <td class="num">{{ $total['master'] > 0 ? number_format($total['master'], 2) : '' }}</td>
                <td class="num">{{ number_format($total['pso'], 2) }}</td>
                <td class="num">{{ number_format($total['psi'], 2) }}</td>
                <td class="num">{{ number_format($total['income'], 2) }}</td>
                <td class="num">{{ abs($total['adjustment']) >= 0.005 ? ($total['adjustment'] > 0 ? '+' : '-').number_format(abs($total['adjustment']), 2) : '' }}</td>
                <td></td>
                <td class="num">{{ number_format($total['system'], 2) }}</td>
                <td class="num">{{ number_format($total['cost'], 2) }}</td>
            </tr>
        </tfoot>
    </table>
</body>
</html>
