<?php

namespace App\Support;

use App\Filament\Pages\ReportDetail;

/**
 * Daily Total Cash Receipt Report for the accounts team (client, via user 22 Dec 2026): the Daily Cash Bill Closing
 * (by branch) and the Daily COD Closing (by lorry) in one report, each line once, with one summary of cash, bank in
 * and eWallet. The client's own version listed every line twice (under its account and under Cash in hand).
 */
class DailyCashReceipt
{
    public const COLUMNS = ['cash' => 'Cash', 'bank' => 'Bank in', 'ewallet' => 'eWallet', 'other' => 'Extra money used'];

    /**
     * @return array{
     *   columns: array<string, string>,
     *   bills: list<array<string, mixed>>, bills_total: array<string, mixed>,
     *   cod: list<array<string, mixed>>, cod_total: array<string, mixed>,
     *   summary: list<array<string, mixed>>, grand: array<string, mixed>
     * }
     */
    public static function data(int|string|null $branchId, ?string $from, ?string $to): array
    {
        $blank = fn (): array => ['cash' => 0.0, 'bank' => 0.0, 'ewallet' => 0.0, 'other' => 0.0, 'total' => 0.0];
        $add = function (array $sum, string $column, float $amount): array {
            $sum[$column] = round($sum[$column] + $amount, 2);
            $sum['total'] = round($sum['total'] + $amount, 2);

            return $sum;
        };

        // 1. Cash Bills: the payments of the Daily Cash Bill Closing, by the branch of the bill's order
        $bills = [];
        $billsTotal = $blank() + ['count' => 0];
        $payments = ReportDetail::closingQuery($branchId, null, $from, $to)
            ->with(['cashBill.quotations.saLocation', 'invoice.quotations.saLocation'])
            ->get();

        foreach ($payments as $payment) {
            $bill = ReportDetail::billOf($payment);
            $location = $bill?->quotations->map->saLocation->filter()->first();
            $key = $location ? 'L'.$location->id : 'none';
            $bills[$key] ??= $blank() + ['label' => $location ? $location->code.' - '.$location->name : 'No branch', 'ids' => []];
            $bills[$key] = $add($bills[$key], ReportDetail::closingGroup((string) $payment->method), (float) $payment->amount);
            $bills[$key]['ids'][$bill?->id ?? 'p'.$payment->id] = true;
            $billsTotal = $add($billsTotal, ReportDetail::closingGroup((string) $payment->method), (float) $payment->amount);
        }

        $bills = collect($bills)->sortBy('label')->map(fn (array $row) => ['count' => count($row['ids'])] + array_diff_key($row, ['ids' => 1]))->values()->all();
        $billsTotal['count'] = array_sum(array_column($bills, 'count'));

        // 2. COD hand-ins: the lorries of the Daily COD Closing
        $cod = [];
        $codTotal = $blank() + ['count' => 0];
        foreach (ReportDetail::codClosingQuery($from, $to)->get() as $handIn) {
            $column = $handIn->method === 'bank_in' ? 'bank' : 'cash';
            $cod[] = $add($blank(), $column, (float) $handIn->received_amount) + [
                'label' => $handIn->lorry_no ?: '—',
                'driver' => $handIn->driver?->name,
                'count' => (int) $handIn->csn_count,
            ];
            $codTotal = $add($codTotal, $column, (float) $handIn->received_amount);
            $codTotal['count'] += (int) $handIn->csn_count;
        }

        // 3. Summary
        $grand = $blank();
        foreach (['cash', 'bank', 'ewallet', 'other', 'total'] as $column) {
            $grand[$column] = round($billsTotal[$column] + $codTotal[$column], 2);
        }

        return [
            // the extra money of a voided order is a column only when some was used
            'columns' => array_filter(self::COLUMNS, fn ($label, $key) => $key !== 'other' || $grand['other'] > 0, ARRAY_FILTER_USE_BOTH),
            'bills' => $bills,
            'bills_total' => $billsTotal,
            'cod' => $cod,
            'cod_total' => $codTotal,
            'summary' => [['label' => 'Cash Bills'] + $billsTotal, ['label' => 'COD hand-ins'] + $codTotal],
            'grand' => $grand,
        ];
    }

    /** @return list<list<string|int|float>> the report as rows of a CSV */
    public static function csvRows(array $data): array
    {
        $columns = $data['columns'];
        $money = fn (array $row): array => [...array_map(fn ($key) => number_format((float) $row[$key], 2, '.', ''), array_keys($columns)), number_format((float) $row['total'], 2, '.', '')];
        $rows = [['CASH BILLS (by branch)'], ['Branch', 'Bills', ...array_values($columns), 'Total']];
        foreach ($data['bills'] as $row) {
            $rows[] = [$row['label'], $row['count'], ...$money($row)];
        }
        $rows[] = ['Total', $data['bills_total']['count'], ...$money($data['bills_total'])];
        $rows[] = [];
        $rows[] = ['COD HAND-INS (by lorry)'];
        $rows[] = ['Lorry no.', 'Driver', 'CSNs', ...array_values($columns), 'Total'];
        foreach ($data['cod'] as $row) {
            $rows[] = [$row['label'], $row['driver'], $row['count'], ...$money($row)];
        }
        $rows[] = ['Total', '', $data['cod_total']['count'], ...$money($data['cod_total'])];
        $rows[] = [];
        $rows[] = ['SUMMARY'];
        $rows[] = ['', ...array_values($columns), 'Total'];
        foreach ($data['summary'] as $row) {
            $rows[] = [$row['label'], ...$money($row)];
        }
        $rows[] = ['TOTAL RECEIVED', ...$money($data['grand'])];

        return $rows;
    }
}
