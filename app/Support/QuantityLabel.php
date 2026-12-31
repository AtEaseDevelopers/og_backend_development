<?php

namespace App\Support;

use App\Domains\MasterData\Models\Uom;

/**
 * Quantity text for documents and lists. A product priced from the UOM price list stores its UOM master
 * code as the line's unit (e.g. EXTRA_LONG_CARTON_40KG_60KG_L_186_310_CM_OTH): the product itself is the
 * unit, so only the number is shown. Short packaging units (CTN, PAILS, KG …) are kept: "6 PAILS".
 */
class QuantityLabel
{
    /** @var array<string, true>|null */
    private static ?array $masterCodes = null;

    public static function format(mixed $quantity, ?string $uom): string
    {
        $qty = rtrim(rtrim(number_format((float) ($quantity ?? 0), 3, '.', ''), '0'), '.');
        $unit = static::unit($uom);

        return $unit !== null ? $qty.' '.$unit : $qty;
    }

    /**
     * "2 CTN Test Carton" for a list of goods: the quantity, the unit and the item's name. The unit is left out when
     * it is a product code or says the same as the name (a chartered lorry: unit 20_FT_LORRY, item 20 FT LORRY -
     * client, 31 Dec 2026: the commission page showed the words twice). Use this wherever the three are joined.
     */
    public static function withItem(mixed $quantity, ?string $uom, ?string $itemName): string
    {
        $plain = fn (?string $text): string => (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower((string) $text));
        $unit = static::unit($uom);
        $unit = $unit !== null && $plain($unit) !== '' && str_contains($plain($itemName), $plain($unit)) ? null : $unit;

        return trim(static::format($quantity, $unit).' '.trim((string) $itemName));
    }

    /** The unit to print, or null when there is none to show (blank, or a UOM master product code). */
    public static function unit(?string $uom): ?string
    {
        $uom = trim((string) $uom);

        if ($uom === '' || static::isMasterCode($uom)) {
            return null;
        }

        return strtoupper($uom);
    }

    public static function isMasterCode(string $uom): bool
    {
        static::$masterCodes ??= Uom::query()->pluck('code')->mapWithKeys(fn ($code) => [strtoupper((string) $code) => true])->all();

        // codes are long underscore keys; anything that looks like one is a product code even if renamed since
        return isset(static::$masterCodes[strtoupper($uom)]) || (str_contains($uom, '_') && strlen($uom) > 12);
    }
}
