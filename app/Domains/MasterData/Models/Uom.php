<?php

namespace App\Domains\MasterData\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Uom extends Model
{
    public const MEASUREMENT = 'measurement';

    public const ITEM = 'item';

    /** A chartered lorry trip (user, 21 Oct 2026: lorries are products too, priced per destination like the others). */
    public const LORRY = 'lorry';

    public const CATEGORIES = [self::MEASUREMENT => 'Measurement', self::ITEM => 'Item', self::LORRY => 'Chartered Lorry'];

    /**
     * A chartered lorry as a dropdown shows it (user, 30 Nov 2026): its name with its weight in brackets -
     * "10 FT Lorry (5,000 kg)" - from the Weight (kg) of Master Data → Chartered Lorries; the name alone without one.
     * The product's name itself (what an order and its documents print) is unchanged.
     */
    /**
     * Where a chartered lorry stands in a dropdown (user, 2 Dec 2026): the lorries named by their tonnage first
     * ("3 Ton Lorry"), then the others by their length in feet - 10 FT, 15 FT, 20 FT, 24 FT, 30 FT, 40 FT. A name
     * without a number comes last, by its name.
     *
     * @return array{0: int, 1: float, 2: string}
     */
    public static function lorryOrder(?string $name): array
    {
        $name = trim((string) $name);

        if (preg_match('/(\d+(?:\.\d+)?)\s*(TON|T|FT|FEET|FOOT)\b/i', $name, $m)) {
            return [in_array(strtoupper($m[2]), ['TON', 'T'], true) ? 0 : 1, (float) $m[1], mb_strtolower($name)];
        }

        return [2, 0.0, mb_strtolower($name)];
    }

    public static function lorryLabel(?string $name, mixed $weight): string
    {
        $name = trim((string) $name);

        if (! is_numeric($weight) || (float) $weight <= 0) {
            return $name;
        }

        return $name.' ('.rtrim(rtrim(number_format((float) $weight, 2), '0'), '.').' kg)';
    }

    /** A product of the client's price list is one size / weight band of an item (category measurement | item | lorry). */
    protected $fillable = [
        'branch_id', 'code', 'name', 'is_active', 'category', 'sub_category', 'base_item',
        'min_lwh', 'max_lwh', 'min_length', 'max_length', 'max_width', 'max_height', 'min_weight', 'max_weight',
        // priced per kg (client, 1 Nov 2026): the range price is a rate per kg, the unit price = rate × weight
        'priced_per_kg',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'priced_per_kg' => 'boolean',
            'min_lwh' => 'decimal:2',
            'max_lwh' => 'decimal:2',
            'min_length' => 'decimal:2',
            'max_length' => 'decimal:2',
            'max_width' => 'decimal:2',
            'max_height' => 'decimal:2',
            'min_weight' => 'decimal:2',
            'max_weight' => 'decimal:2',
        ];
    }

    /**
     * Per company (user, 28 Oct 2026): in the panel every query sees the current company's rows only, and a new row
     * belongs to the current company. Outside a company (console, migrations) nothing is filtered.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $query): void {
            if ($branchId = \App\Support\CurrentCompany::branchId()) {
                $query->where($query->qualifyColumn('branch_id'), $branchId);
            }
        });

        static::creating(function (self $row): void {
            // branch_id exists only from 2026_10_28_120000; price-list import runs before that on migrate
            if (! \Illuminate\Support\Facades\Schema::hasColumn($row->getTable(), 'branch_id')) {
                return;
            }

            $row->branch_id ??= \App\Support\CurrentCompany::branchId();
        });
    }

    public function rateTiers(): HasMany
    {
        return $this->hasMany(UomRateTier::class);
    }
}
