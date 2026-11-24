<?php

namespace App\Support;

use App\Domains\MasterData\Models\Location;

/**
 * The "Additional charges" of a quotation (user, 25 Nov 2026 - section 3 of Create quotation and a block under the
 * quotation PDF, as the client's "ADDITIONAL CHARGES ... PICK UP POINT RAWANG ADD(+) RM 100-00 PER SERVICES"): for
 * each product with a pickup location, its pick-up minimum plus the Extra charges keyed in on the product.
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
    public static function lines(array $pairs): array
    {
        $rows = [];

        foreach (array_values($pairs) as $n => $pair) {
            $item = (array) (($pair['items'] ?? [])[0] ?? []);
            $minimum = is_numeric($item['special']['pickup_min_charge'] ?? null) ? (float) $item['special']['pickup_min_charge'] : 0.0;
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
