<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Daily Total Cash Receipt {{ $from->format('d/m/Y') }}</title>
    {{-- Daily Total Cash Receipt Report for the accounts team (client, via user 22 Dec 2026); black only --}}
    <style>
        @page { margin: 26px 30px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #000; }
        .head { width: 100%; margin-bottom: 4px; }
        .head td { vertical-align: top; }
        .company { font-size: 13px; font-weight: bold; }
        .title { font-size: 12px; font-weight: bold; margin-top: 6px; }
        .right { text-align: right; }
        .tcr-title { font-weight: bold; font-size: 10.5px; margin: 16px 0 4px; }
        .tcr { width: 100%; border-collapse: collapse; }
        .tcr th, .tcr td { border: 1px solid #000; padding: 4px 6px; text-align: left; }
        .tcr .num { text-align: right; }
        .tcr .sum td { font-weight: bold; }
        .tcr .grand td { border-top: 2px solid #000; font-size: 11px; }
        .tcr-summary { width: 70%; }
        .sign { width: 100%; margin-top: 44px; }
        .sign td { width: 33%; padding-right: 30px; }
        .sign .line { border-top: 1px solid #000; padding-top: 4px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <div class="company">{{ $company_name }}</div>
                <div class="title">DAILY TOTAL CASH RECEIPT REPORT</div>
                <div>Received date : {{ $from->format('d/m/Y') }} to {{ $until->format('d/m/Y') }}</div>
            </td>
            <td class="right">Printed : {{ now()->format('d/m/Y H:i') }}</td>
        </tr>
    </table>

    @include('reports.total-cash-receipt-tables', ['data' => $data])

    <table class="sign">
        <tr>
            <td><div style="height: 44px;"></div><div class="line">Prepared by</div></td>
            <td><div style="height: 44px;"></div><div class="line">Checked by</div></td>
            <td><div style="height: 44px;"></div><div class="line">Received by</div></td>
        </tr>
    </table>
</body>
</html>
