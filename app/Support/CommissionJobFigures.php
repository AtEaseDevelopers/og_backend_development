<?php

namespace App\Support;

use App\Domains\MasterData\Models\TransferCode;
use Illuminate\Support\Collection;

/**
 * The figures of one job on a lorry's commission page, in the columns of the client's sheet (30 Dec 2026):
 * AC Amount (the CSNs' amount before tax), Expenses (their additional charges), Sales Amount (AC - Expenses),
 * Master Cost (a job of a transfer code only: Sales Amount x the code's main lorry %), PSO, PSI (the job's PSO / PSI
 * commission lines), Lorry Income (Master Cost for a job of a transfer code; the PSI for a job that carries another
 * lorry's goods; else the Sales Amount), System (the system's commission), Cost Adjustment (the commission to pay)
 * and Adjustment (Cost Adjustment - System, RM).
 */
class CommissionJobFigures
{
    public const SUMS = ['ac', 'expenses', 'sales', 'pso', 'psi', 'income', 'system', 'cost', 'adjustment'];

    /** @var array<string, ?TransferCode> */
    private static array $percents = [];

    /**
     * @param  Collection<int, \App\Domains\Commission\Models\CommissionLineItem>  $group  the lines of one job
     * @param  (callable(\App\Domains\Commission\Models\CommissionLineItem): float)|null  $entered  the amount now keyed in for a line
     * @return array<string, mixed>
     */
    public static function of(Collection $group, ?callable $entered = null): array
    {
        $entered ??= fn ($line): float => (float) $line->amount;
        $sheet = $group->first()?->deliveryOrder?->jobSheet;
        $csns = $group->unique('consignment_note_id');

        $ac = (float) $csns->sum(fn ($line) => (float) ($line->consignmentNote?->amountBeforeTax() ?? 0));
        $expenses = (float) $csns->sum(fn ($line) => (float) ($line->consignmentNote?->extraChargesTotal() ?? 0));
        $sales = round($ac - $expenses, 2);
        $pso = (float) $group->where('line_type', 'pso')->sum(fn ($line) => $entered($line));
        $psi = (float) $group->where('line_type', 'psi')->sum(fn ($line) => $entered($line));

        $code = filled($sheet?->transfer_code) ? (string) $sheet->transfer_code : null;
        $found = $code ? static::code($sheet->company_id, $code) : null;
        // CSN by CSN: a code may have another % for a CSN of more than an amount (JO, more than RM 200)
        $master = $found ? round((float) $csns->sum(function ($line) use ($found): float {
            $csnSales = max(0.0, (float) ($line->consignmentNote?->amountBeforeTax() ?? 0) - (float) ($line->consignmentNote?->extraChargesTotal() ?? 0));

            // profit sharing is rounded up to the whole ringgit (client, 31 Dec 2026)
            return \App\Domains\Commission\Actions\TransferCodeCommission::up($csnSales * $found->sharesFor($csnSales)['main'] / 100);
        }), 2) : null;

        // a code without percentages (C, S: a fixed fee agreed with the agency; client, 31 Dec 2026): the fee keyed
        // in as a fixed adjustment is multiplied by the general goods rate (x 0.73)
        $feeRate = $found && $found->main_lorry_percent === null
            ? (100 - (float) \App\Domains\MasterData\Models\CommissionGoodsRate::forCompany($sheet->company_id)['general']) / 100
            : null;
        $master = $feeRate !== null ? null : $master;

        $system = round((float) $group->sum(fn ($line) => (float) ($line->system_amount ?? $line->amount)), 2);
        $cost = round((float) $group->sum(fn ($line) => $entered($line)), 2);

        return [
            'ac' => $ac,
            'expenses' => $expenses,
            'sales' => $sales,
            'code' => $code,
            'master' => $master,
            'pso' => $pso,
            'psi' => $psi,
            'income' => $master ?? ($psi > 0 ? $psi : $sales),
            'fee_rate' => $feeRate,
            'system' => $system,
            'cost' => $cost,
            'adjustment' => round($cost - $system, 2),
        ];
    }

    /**
     * The cost of a job after the adjustment keyed in: "25" % leaves 75% of the Lorry Income; a fixed amount is the
     * cost - for a job of a code without percentages (C, S) it is the agency's fee, x 0.73. Rounded up to the whole
     * ringgit (client, 31 Dec 2026); a fixed amount that is the cost itself stays as keyed in.
     */
    public static function adjusted(array $figures, string $type, float $value): float
    {
        $up = fn (float $amount): float => \App\Domains\Commission\Actions\TransferCodeCommission::up($amount);

        if ($type === 'fixed') {
            return max(0, ($figures['fee_rate'] ?? null) !== null ? $up($value * $figures['fee_rate']) : round($value, 2));
        }

        return max(0, $up((float) $figures['income'] * (100 - $value) / 100));
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @return array<string, float>
     */
    public static function total(iterable $rows): array
    {
        $rows = collect($rows);

        return collect(self::SUMS)->mapWithKeys(fn (string $key) => [$key => round((float) $rows->sum($key), 2)])
            ->put('master', round((float) $rows->sum(fn (array $row) => (float) ($row['master'] ?? 0)), 2))
            ->all();
    }

    /** A company's transfer code (Master Data -> Transfer Codes); null when the code is not found. */
    private static function code(?int $companyId, string $code): ?TransferCode
    {
        return self::$percents[$companyId.'|'.$code] ??= TransferCode::query()->withoutGlobalScopes()
            ->when($companyId, fn ($query) => $query->where('company_id', $companyId))
            ->where('code', $code)
            ->first();
    }

    public static function flush(): void
    {
        self::$percents = [];
    }
}
