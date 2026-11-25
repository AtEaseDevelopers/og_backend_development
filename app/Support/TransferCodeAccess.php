<?php

namespace App\Support;

use App\Domains\MasterData\Models\TransferCode;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a user with transfer codes sees (user, 26 Nov 2026): a user given transfer code A (Master Data -> Transfer
 * Codes -> Staff) sees only the CSNs of code A (the CSN's own code or a subsheet's) and only the lorries of code A.
 * The other documents (jobs, delivery orders, orders) are not limited by transfer code. A user without a transfer
 * code, and a Super Admin, see everything.
 */
class TransferCodeAccess
{
    /** @var array<int, list<string>|null> */
    private static array $cache = [];

    /** The signed-in user's active transfer codes of the opened company; null = not limited. @return list<string>|null */
    public static function codes(): ?array
    {
        $user = auth()->user();

        if (! $user || $user->hasRole('super_admin')) {
            return null;
        }

        $key = (int) $user->id.'|'.(int) CurrentCompany::id();

        if (! array_key_exists($key, self::$cache)) {
            $codes = TransferCode::query()
                ->where('is_active', true)
                ->whereHas('staff', fn (Builder $q) => $q->whereKey($user->id))
                ->orderBy('code')
                ->pluck('code')
                ->all();
            self::$cache[$key] = $codes === [] ? null : $codes;
        }

        return self::$cache[$key];
    }

    /** @return list<int>|null the ids of those codes */
    public static function ids(): ?array
    {
        $codes = static::codes();

        return $codes === null ? null : TransferCode::query()->whereIn('code', $codes)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** Lorries: only those of the user's codes. */
    public static function lorries(Builder $query): Builder
    {
        $ids = static::ids();

        return $ids === null ? $query : $query->whereIn($query->qualifyColumn('transfer_code_id'), $ids);
    }

    /** CSNs: only those of the user's codes - the CSN's own code or one of its subsheets' (user, 26 Nov 2026). */
    public static function csns(Builder $query): Builder
    {
        $codes = static::codes();

        if ($codes === null) {
            return $query;
        }

        $ids = static::ids();

        return $query->where(fn (Builder $q) => $q
            ->whereIn($q->qualifyColumn('transfer_code_id'), $ids)
            ->orWhereHas('subsheets', fn (Builder $s) => $s->whereIn('transfer_code', $codes)));
    }
}
