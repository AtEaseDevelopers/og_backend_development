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

    /**
     * The sizes of a measurement product from the smallest to the biggest, under a heading per product (client,
     * 7 Dec 2026: "Carton" then its sizes, "Big Carton" then its sizes; not by the alphabet, where "31-50 kg" came
     * before "up to 30 kg"). The products by their shortest length limit, then their smallest L+W+H; a product's
     * sizes by L+W+H, length, width, height, then weight. A limit left empty counts as "no limit" (last). Under its
     * heading a size is named without the product ("L+W+H ≤ 149 cm · L ≤ 60 cm · up to 30 kg").
     *
     * @param  iterable<self>  $sizes
     * @return array<string, array<int, string>> product => [id => size]
     */
    public static function groupedSizes(iterable $sizes): array
    {
        $top = fn ($value) => is_numeric($value) ? (float) $value : INF;
        $low = fn ($value) => is_numeric($value) ? (float) $value : 0.0;
        $groups = [];

        foreach ($sizes as $size) {
            $product = trim((string) $size->base_item) ?: trim(explode('·', (string) $size->name, 2)[0]);
            $groups[$product][] = $size;
        }

        $rank = [];

        foreach ($groups as $product => $rows) {
            usort($rows, fn (self $a, self $b) => [$top($a->max_lwh), $low($a->min_lwh), $top($a->max_length), $top($a->max_width), $top($a->max_height), $top($a->max_weight), $low($a->min_weight), mb_strtolower((string) $a->name)]
                <=> [$top($b->max_lwh), $low($b->min_lwh), $top($b->max_length), $top($b->max_width), $top($b->max_height), $top($b->max_weight), $low($b->min_weight), mb_strtolower((string) $b->name)]);
            $groups[$product] = $rows;
            $rank[$product] = [min(array_map(fn (self $row) => $top($row->max_length), $rows)), min(array_map(fn (self $row) => $top($row->max_lwh), $rows)), mb_strtolower($product)];
        }

        uksort($groups, fn (string $a, string $b) => $rank[$a] <=> $rank[$b]);

        $out = [];

        foreach ($groups as $product => $rows) {
            foreach ($rows as $row) {
                $name = trim((string) $row->name);
                $short = $product !== '' && mb_stripos($name, $product) === 0 ? (string) preg_replace('/^[\s·]+/u', '', mb_substr($name, mb_strlen($product))) : $name;
                $out[$product][(int) $row->id] = $short !== '' ? $short : $name;
            }
        }

        return $out;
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
        // a product priced by weight whose rate is per ton (client, 16 Dec 2026: "1 ton & above RM 130 / ton"): the
        // range price is keyed in and kept per ton, the unit price = rate × weight in kg ÷ 1000
        'priced_per_ton',
        // the Drop-off minimum of its price rows is the least ONE PIECE costs (client, 16 Dec 2026, Question 6: a cable
        // drum's minimum depends on its diameter, each drum by its own weight), not the least of the whole record
        'min_charge_per_piece',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'priced_per_kg' => 'boolean',
            'priced_per_ton' => 'boolean',
            'min_charge_per_piece' => 'boolean',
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
