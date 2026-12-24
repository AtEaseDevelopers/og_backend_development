<?php

namespace App\Support;

use App\Domains\MasterData\Models\Uom;
use Illuminate\Support\Facades\DB;

/**
 * How a product line reads on an order, its documents and the portal (client, 29 Nov 2026): with the size and weight
 * the customer or the admin entered - "Carton · L 40 × W 30 × H 20 cm · 12 kg" - not the size band's range of the
 * price list ("Carton · L+W+H ≤ 149 cm · L ≤ 60 cm · up to 30 kg"). The band stays the line's product (item_name,
 * uom): it prices the line and is what a quotation / special price shows.
 */
class ItemLabel
{
    /** @var array<string, array{base: string}>|null the size bands by product code */
    protected static ?array $bands = null;

    /** The name to show for a line. */
    public static function name(?string $itemName, ?string $uom, ?string $dimensions, mixed $weight = null): string
    {
        $itemName = trim((string) $itemName);
        $dimensions = trim((string) $dimensions);
        $band = static::band($uom, $itemName);
        $kg = is_numeric($weight) && (float) $weight > 0 ? static::number((float) $weight).' kg' : null;

        if (! $band) {
            if ($dimensions === '') {
                return $itemName;
            }

            // a size that fits no band (Create order): the line is named by its product and size already, "Pallet ·
            // L 396.24 × W 91.44 × H 60.96 cm · 265 kg" - the size and weight are not written a second time behind
            // it (client, 24 Dec 2026: keyed in once, shown twice). Spaces aside: "L 100 – 150" / "L 100–150".
            $holds = fn (?string $part) => static::holds($itemName, $part);

            // not a size band: its name, with the size entered for it (a portal order's goods)
            return implode(' · ', array_filter([
                $itemName,
                $holds($dimensions) ? null : $dimensions,
                $holds($dimensions) && $holds('·'.$kg) ? null : $kg,
            ]));
        }

        return implode(' · ', array_filter([$band['base'], $dimensions !== '' ? $dimensions : null, $kg]));
    }

    /** Whether an item's name holds a text already (its size, its weight), spaces and capitals aside. */
    public static function holds(?string $name, ?string $part): bool
    {
        $tight = fn (?string $text) => mb_strtolower((string) preg_replace('/\s+/u', '', (string) $text));

        return $tight($part) !== '' && str_contains($tight($name), $tight($part));
    }

    /** The name of a QuotationLine / CsnLine (or any row with item_name, uom, dimensions and weight). */
    public static function of(object|array $line): string
    {
        $line = is_array($line) ? (object) $line : $line;

        return static::name($line->item_name ?? null, $line->uom ?? null, $line->dimensions ?? null, $line->weight ?? null);
    }

    /**
     * "L 40 × W 30 × H 20 cm" from the length, width and height entered on a form row (a portal order of before
     * 26 Nov 2026 may carry min – max: "L 40–50"); null when none was entered.
     */
    public static function size(array $item): ?string
    {
        $parts = [];

        foreach (['length' => 'L', 'width' => 'W', 'height' => 'H'] as $key => $letter) {
            if (! is_numeric($item[$key] ?? null)) {
                continue;
            }

            $max = is_numeric($item[$key.'_max'] ?? null) && (float) $item[$key.'_max'] !== (float) $item[$key] ? '–'.static::number((float) $item[$key.'_max']) : '';
            $parts[] = $letter.' '.static::number((float) $item[$key]).$max;
        }

        return $parts === [] ? null : implode(' × ', $parts).' cm';
    }

    /** The size band a product code (else its name) belongs to: a product with size or weight limits. */
    protected static function band(?string $uom, string $itemName): ?array
    {
        if (static::$bands === null) {
            static::$bands = ['code' => [], 'name' => []];

            $rows = DB::table('uoms')
                ->whereIn('category', [Uom::MEASUREMENT, Uom::ITEM])
                ->where(fn ($q) => $q->whereNotNull('min_lwh')->orWhereNotNull('max_lwh')->orWhereNotNull('min_length')->orWhereNotNull('max_length')
                    ->orWhereNotNull('max_width')->orWhereNotNull('max_height')->orWhereNotNull('min_weight')->orWhereNotNull('max_weight'))
                ->get(['code', 'name', 'category', 'sub_category', 'base_item']);

            foreach ($rows as $row) {
                // a Measurement band is chosen by its product (Carton, Pallet …), an Item band by its base item (Guni Bag)
                $base = trim((string) ($row->category === Uom::MEASUREMENT ? $row->sub_category : ($row->base_item ?: $row->sub_category)));
                $base = $base !== '' ? $base : trim(explode(' · ', (string) $row->name)[0]);
                static::$bands['code'][strtoupper((string) $row->code)] ??= ['base' => $base];
                static::$bands['name'][(string) $row->name] ??= ['base' => $base];
            }
        }

        return static::$bands['code'][strtoupper(trim((string) $uom))] ?? static::$bands['name'][$itemName] ?? null;
    }

    /** Forget the bands read (tests change the products). */
    public static function flush(): void
    {
        static::$bands = null;
    }

    protected static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
