<?php

namespace App\Support;

use App\Domains\MasterData\Models\Location;

/**
 * The "Additional charges" of a quotation (user, 25 Nov 2026 - section 3 of Create quotation and a block under the
 * quotation PDF, as the client's "ADDITIONAL CHARGES ... PICK UP POINT RAWANG ADD(+) RM 100-00 PER SERVICES"): for
 * each pickup location, its pick-up minimum plus the Extra charges keyed in for it. The pick-up minimum is the price
 * list's (kept on the quoted rows); a pickup location whose rows carry none - no product chosen yet, or a product
 * without a price list row - takes the standard one (config og.quotation.pickup_min_charge), so every pickup location
 * is listed with its default charge, extra charges or not (user, 30 Nov 2026).
 */
class QuoteExtraCharges
{
    /**
     * One line per pickup location and amount (two products with the same pickup point and amount share a line; with
     * different amounts each line names its product). A product without a pickup location is listed by its own name
     * when it has extra charges.
     *
     * @param  array<int, array<string, mixed>>  $pairs  the quotation's product blocks
     * @return list<array{label: string, amount: float, minimum: float, extra: float}>
     */
    public static function lines(array $pairs, ?array $pickups = null): array
    {
        $rows = [];
        $pairs = array_values($pairs);
        $standard = (float) config('og.quotation.pickup_min_charge', 250);

        // the quotation's own pickups (client, 1 Dec 2026): one line each - the pick-up minimum (the highest the
        // quoted rows carry, else the standard one) plus that pickup's extra charges
        if (filled($pickups)) {
            $carried = collect($pairs)->map(fn ($pair) => (($pair['items'] ?? [])[0] ?? [])['special']['pickup_min_charge'] ?? null)->filter(fn ($v) => is_numeric($v) && (float) $v > 0)->max();
            $names = Location::query()->withTrashed()->whereIn('id', array_filter(array_column($pickups, 'location_id')))->pluck('name', 'id');
            $lines = [];

            foreach (array_values($pickups) as $n => $pickup) {
                $location = filled($pickup['location_id'] ?? null) ? (int) $pickup['location_id'] : null;
                $extra = is_numeric($pickup['extra_charge'] ?? null) ? (float) $pickup['extra_charge'] : 0.0;
                $minimum = $location ? (float) ($carried ?: $standard) : 0.0;

                if ($minimum + $extra > 0) {
                    $lines[] = [
                        'label' => $location ? 'PICK UP POINT '.mb_strtoupper((string) ($names[$location] ?? '')) : 'PICKUP '.($n + 1),
                        'amount' => round($minimum + $extra, 2),
                        'minimum' => $minimum,
                        'extra' => $extra,
                    ];
                }
            }

            return $lines;
        }
        // the pick-up minimum of a pickup card: the highest its rows carry (a row saved before the cards is its own card)
        $card = fn (array $pair, int $n) => filled($pair['pickup_group'] ?? null) ? 'card:'.$pair['pickup_group'] : 'row:'.$n;
        $carried = [];

        foreach ($pairs as $n => $pair) {
            $value = (($pair['items'] ?? [])[0] ?? [])['special']['pickup_min_charge'] ?? null;

            if (is_numeric($value) && (float) $value > 0) {
                $carried[$card($pair, $n)] = max($carried[$card($pair, $n)] ?? 0.0, (float) $value);
            }
        }

        foreach ($pairs as $n => $pair) {
            $item = (array) (($pair['items'] ?? [])[0] ?? []);
            $minimum = $carried[$card($pair, $n)] ?? $standard;
            $extra = is_numeric($pair['extra_charge'] ?? null) ? (float) $pair['extra_charge'] : 0.0;
            $location = filled($pair['from_location_id'] ?? null) ? (int) $pair['from_location_id'] : null;
            // without a pickup location the pick-up minimum does not apply: only the extra charges are listed
            $amount = round(($location ? $minimum : 0.0) + $extra, 2);

            if ($amount <= 0) {
                continue;
            }

            $rows[] = [
                'location' => $location,
                'product' => trim((string) ($item['item_name'] ?? '')) ?: 'Product '.($n + 1),
                'amount' => $amount,
                'minimum' => $location ? $minimum : 0.0,
                'extra' => $extra,
            ];
        }

        $names = Location::query()->withTrashed()->whereIn('id', array_filter(array_column($rows, 'location')))->pluck('name', 'id');
        // a pickup point listed with more than one amount: each line names its product
        $amounts = [];

        foreach ($rows as $row) {
            $amounts[$row['location'] ?? 0][(string) $row['amount']] = true;
        }

        $lines = [];

        foreach ($rows as $row) {
            $point = $row['location'] ? 'PICK UP POINT '.mb_strtoupper((string) ($names[$row['location']] ?? '')) : mb_strtoupper($row['product']);
            $several = $row['location'] && count($amounts[$row['location']]) > 1;
            $key = $point.'|'.$row['amount'].($several ? '|'.$row['product'] : '');

            $lines[$key] ??= [
                'label' => $point.($several ? ' ('.mb_strtoupper($row['product']).')' : ''),
                'amount' => $row['amount'],
                'minimum' => $row['minimum'],
                'extra' => $row['extra'],
            ];
        }

        return array_values($lines);
    }
}
