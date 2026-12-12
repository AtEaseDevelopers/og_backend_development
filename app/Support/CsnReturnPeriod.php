<?php

namespace App\Support;

use App\Domains\MasterData\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * The CSN return period (client, via user 12 Dec 2026): the days after the completed delivery date within which the
 * signed CSN must come back; after that the CSN is Unreturned (status Missing). 7 days by default, set per company on
 * the Unreturned CSN Monitoring page and applied to all its branches (kept on the company's `branches` row, as the
 * default pick-up minimum is).
 */
class CsnReturnPeriod
{
    /** @var array<int, int> */
    private static array $days = [];

    public static function default(): int
    {
        return max(1, (int) config('og.missing_csn_days', 7));
    }

    /** The return period of a company (the tenant company id on CSNs and orders). */
    public static function days(?int $companyId = null): int
    {
        $companyId ??= CurrentCompany::id();

        if (! $companyId) {
            return static::default();
        }

        return static::$days[$companyId] ??= (function () use ($companyId): int {
            $branchId = Company::query()->withoutGlobalScopes()->whereKey($companyId)->value('branch_id');
            $days = $branchId ? (int) DB::table('branches')->where('id', $branchId)->value('csn_return_days') : 0;

            return $days > 0 ? $days : static::default();
        })();
    }

    public static function set(int $companyId, int $days): void
    {
        $branchId = Company::query()->withoutGlobalScopes()->whereKey($companyId)->value('branch_id');

        if ($branchId) {
            DB::table('branches')->where('id', $branchId)->update(['csn_return_days' => max(1, $days)]);
        }

        unset(static::$days[$companyId]);
    }
}
