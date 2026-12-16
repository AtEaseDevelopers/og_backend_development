<?php

namespace App\Support;

use App\Domains\MasterData\Models\Uom;
use Illuminate\Support\Collection;

/**
 * The size band of goods (user, 2 Nov 2026): the product of a Measurement sub-category (Carton, Pallet, …) or of an
 * Item (Cable Drum, Coil, Drum, …) whose limits the goods' L, W, H and weight fit — L+W+H, length, width, height and
 * weight ranges of the price list. Create order and the customer portal enter one value each (only the ones the
 * item's bands use); Create quotation enters min – max ranges, and the whole range must lie inside the band. The
 * tightest band wins when several fit; a per-kg band only when no per-piece band fits.
 */
class MeasurementBand
{
    public const DIMS = ['length', 'width', 'height', 'weight'];

    /**
     * @param  array{l: ?array{float, float}, w: ?array{float, float}, h: ?array{float, float}, kg: ?float}  $size  each as [min, max]; null = not entered
     * @param  Collection<int, Uom>  $candidates  the products (bands) to choose from
     */
    public static function pick(array $size, Collection $candidates): ?Uom
    {
        // a limit the band has must be met by a value entered; a band without that limit ignores the value
        $within = function (?array $range, $min, $max): bool {
            if ($min === null && $max === null) {
                return true;
            }

            if ($range === null) {
                return false;
            }

            return ($min === null || min($range) >= (float) $min - 0.0001) && ($max === null || max($range) <= (float) $max + 0.0001);
        };
        $lwh = ($size['l'] ?? null) !== null && ($size['w'] ?? null) !== null && ($size['h'] ?? null) !== null
            ? [$size['l'][0] + $size['w'][0] + $size['h'][0], $size['l'][1] + $size['w'][1] + $size['h'][1]]
            : null;
        $kg = ($size['kg'] ?? null) !== null ? [$size['kg'], $size['kg']] : null;

        return $candidates
            ->filter(fn (Uom $uom) => $within($lwh, $uom->min_lwh, $uom->max_lwh)
                && $within($size['l'] ?? null, $uom->min_length, $uom->max_length)
                && $within($size['w'] ?? null, null, $uom->max_width)
                && $within($size['h'] ?? null, null, $uom->max_height)
                && $within($kg, $uom->min_weight, $uom->max_weight))
            ->sortBy([
                fn (Uom $a, Uom $b) => (int) $a->priced_per_kg <=> (int) $b->priced_per_kg,
                fn (Uom $a, Uom $b) => ($a->max_lwh === null ? INF : (float) $a->max_lwh) <=> ($b->max_lwh === null ? INF : (float) $b->max_lwh),
                fn (Uom $a, Uom $b) => ($a->max_weight === null ? INF : (float) $a->max_weight) <=> ($b->max_weight === null ? INF : (float) $b->max_weight),
            ])
            ->first();
    }

    /**
     * The sizes an item's bands use (length, width, height, weight), so the form asks only for those.
     *
     * @param  Collection<int, Uom>  $bands
     * @return list<string>
     */
    public static function limitsUsed(Collection $bands): array
    {
        $used = [];

        foreach ($bands as $uom) {
            $lwh = $uom->min_lwh !== null || $uom->max_lwh !== null;

            if ($lwh || $uom->min_length !== null || $uom->max_length !== null) {
                $used['length'] = true;
            }

            if ($lwh || $uom->max_width !== null) {
                $used['width'] = true;
            }

            if ($lwh || $uom->max_height !== null) {
                $used['height'] = true;
            }

            if ($uom->min_weight !== null || $uom->max_weight !== null) {
                $used['weight'] = true;
            }
        }

        return array_values(array_filter(self::DIMS, fn (string $dim) => isset($used[$dim])));
    }

    /**
     * The band of goods from single values, by their type: a Measurement packing (sub-category) or an Item (sub-category
     * and base item), among a company's active products (the portal, where no company is current). A product without
     * any limit (e.g. an air compressor model) is the band itself.
     *
     * @param  array{length?: mixed, width?: mixed, height?: mixed, weight?: mixed}  $values
     */
    public static function forGoods(?int $branchId, string $category, string $subCategory, ?string $baseItem, array $values): ?Uom
    {
        $candidates = Uom::query()->withoutGlobalScopes()
            ->where('is_active', true)
            ->where('category', $category)
            ->whereRaw('LOWER(sub_category) = ?', [mb_strtolower(trim($subCategory))])
            ->when($category === Uom::ITEM && filled($baseItem), fn ($q) => $q->whereRaw('LOWER(base_item) = ?', [mb_strtolower(trim((string) $baseItem))]))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        return static::pickFromValues($values, $candidates);
    }

    /**
     * The band among candidates from single values (null where not entered); every size the bands use must be entered,
     * else nothing is picked — except a lone product without limits.
     *
     * @param  array{length?: mixed, width?: mixed, height?: mixed, weight?: mixed}  $values
     * @param  Collection<int, Uom>  $candidates
     */
    public static function pickFromValues(array $values, Collection $candidates): ?Uom
    {
        if ($candidates->isEmpty()) {
            return null;
        }

        $limits = static::limitsUsed($candidates);

        if ($limits === []) {
            return $candidates->count() === 1 ? $candidates->first() : null;
        }

        // a cable drum's diameter is optional (client, 16 Dec 2026, Question 6): without one it is the smallest size,
        // so it is priced by its weight with the lowest minimum
        if (! is_numeric($values['length'] ?? null) && $candidates->contains(fn (Uom $uom) => (bool) $uom->min_charge_per_piece)) {
            $values['length'] = $candidates->min(fn (Uom $uom) => (float) ($uom->min_length ?? 0));
        }

        $num = fn (string $key) => is_numeric($values[$key] ?? null) ? (float) $values[$key] : null;

        foreach ($limits as $dim) {
            if ($num($dim) === null) {
                return null;
            }
        }

        $range = fn (string $key) => $num($key) === null ? null : [$num($key), $num($key)];

        return static::pick(['l' => $range('length'), 'w' => $range('width'), 'h' => $range('height'), 'kg' => $num('weight')], $candidates);
    }

    /**
     * The goods the portal offers, every company: packing types (Measurement sub-categories) and items (Item sub-category
     * + base item), each with the sizes it needs.
     *
     * @return array{packing: list<array{value: string, label: string, dims: list<string>}>, items: list<array{value: string, label: string, dims: list<string>}>}
     */
    public static function portalGoods(?int $branchId = null): array
    {
        $rows = Uom::query()->withoutGlobalScopes()
            ->where('is_active', true)
            ->whereIn('category', [Uom::MEASUREMENT, Uom::ITEM])
            ->whereNotNull('sub_category')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        $packing = $rows->where('category', Uom::MEASUREMENT)->groupBy('sub_category')->sortKeys()
            ->map(fn (Collection $bands, string $sub) => ['value' => Uom::MEASUREMENT.':'.$sub, 'label' => $sub, 'dims' => self::DIMS])
            ->values()->all();
        $items = $rows->where('category', Uom::ITEM)->groupBy(fn (Uom $u) => $u->sub_category.'|'.($u->base_item ?: $u->sub_category))->sortKeys()
            ->map(function (Collection $bands, string $key) {
                [$sub, $base] = explode('|', $key, 2);

                return ['value' => Uom::ITEM.':'.$sub.'|'.$base, 'label' => $base === $sub ? $base : $sub.' · '.$base, 'dims' => static::limitsUsed($bands)];
            })
            ->values()->all();

        return ['packing' => $packing, 'items' => $items];
    }

    /**
     * A portal goods value ("measurement:Carton", "item:Cable|Cable Drum") as [category, sub-category, base item].
     *
     * @return array{0: string, 1: string, 2: ?string}|null
     */
    public static function parseGoods(?string $value): ?array
    {
        if (! $value || ! str_contains($value, ':')) {
            return null;
        }

        [$category, $rest] = explode(':', $value, 2);

        if (! in_array($category, [Uom::MEASUREMENT, Uom::ITEM], true) || trim($rest) === '') {
            return null;
        }

        [$sub, $base] = array_pad(explode('|', $rest, 2), 2, null);

        return [$category, trim($sub), $base !== null ? trim($base) : null];
    }

    /**
     * A size that fits a band, to start an order row from (user, 25 Nov 2026: staff forget which sizes a product
     * has - they choose the size and edit it): L, W and H as min - max and the weight, '' where the band has no
     * limit to go by. Each side takes its own limit (L min - max, W and H up to their max); a side without one
     * shares what the band's L+W+H allows; the weight is the band's heaviest.
     *
     * @return array{length: string, length_max: string, width: string, width_max: string, height: string, height_max: string, weight: string}
     */
    public static function sampleSize(Uom $band): array
    {
        $num = fn ($value) => $value === null ? null : (float) $value;
        $max = ['length' => $num($band->max_length), 'width' => $num($band->max_width), 'height' => $num($band->max_height)];
        $min = ['length' => $num($band->min_length) ?? 0.0, 'width' => 0.0, 'height' => 0.0];

        // the sides without a limit of their own share the rest of the band's L+W+H
        $open = array_keys(array_filter($max, fn ($value) => $value === null));

        if ($open !== [] && $band->max_lwh !== null) {
            $share = max(0.0, ((float) $band->max_lwh - array_sum(array_filter($max, fn ($value) => $value !== null))) / count($open));

            foreach ($open as $dim) {
                $max[$dim] = floor($share * 100) / 100;
            }
        }

        // every side has a maximum but together they pass the band's L+W+H: the largest sides are brought down to an
        // equal share (never under a side's own minimum), so the three still add up to what the band allows
        if ($band->max_lwh !== null && ! in_array(null, $max, true) && array_sum($max) > (float) $band->max_lwh + 0.0001) {
            $left = (float) $band->max_lwh;
            $dims = array_keys($max);
            asort($max);

            foreach (array_keys($max) as $n => $dim) {
                $share = floor($left / (count($dims) - $n) * 100) / 100;
                $max[$dim] = max($min[$dim], min($max[$dim], $share));
                $left -= $max[$dim];
            }

            $max = array_merge(array_flip($dims), $max);
        }

        // the band's smallest L+W+H: the minimums are raised, side by side, as far as each side's maximum lets them
        for ($round = 0; $round < 3 && $band->min_lwh !== null; $round++) {
            $need = (float) $band->min_lwh - array_sum($min);
            $room = array_filter(array_keys($min), fn (string $dim) => $max[$dim] === null || $max[$dim] - $min[$dim] > 0.0001);

            if ($need <= 0.0001 || $room === []) {
                break;
            }

            foreach ($room as $dim) {
                $add = ceil($need / count($room) * 100) / 100;
                $min[$dim] += $max[$dim] === null ? $add : min($add, $max[$dim] - $min[$dim]);
            }
        }

        $text = fn (?float $value) => $value === null ? '' : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $size = [];

        foreach (['length', 'width', 'height'] as $dim) {
            // no limit at all for this side: left for the user to key in
            $known = $max[$dim] !== null || $min[$dim] > 0.0001;
            $size[$dim] = $known ? $text($min[$dim]) : '';
            $size[$dim.'_max'] = $text($max[$dim]);
        }

        $size['weight'] = $text($num($band->max_weight) ?? $num($band->min_weight));

        return $size;
    }
}
