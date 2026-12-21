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
    /**
     * The notes printed under a quotation (section 3 of Create quotation shows them, client 1 Dec 2026): the minimum
     * charge per pick up - the one keyed in on the quotation, else the highest its rows carry, else the standard
     * one - and the construction site minimum - the one keyed in on the quotation, else the highest its rows carry,
     * else the standard one.
     *
     * @param  array<string, mixed>  $form  the quotation's form (pickups, construction_min_charge)
     * @return array{pickup: float, pickup_default: float, construction: float, construction_default: float, lines: list<string>, surcharge: string}
     */
    public static function notes(array $pairs, array $form, bool $priceList = false): array
    {
        $carried = fn (string $key) => collect($pairs)->flatMap(fn ($pair) => array_map(fn ($item) => ((array) ($item['special'] ?? []))[$key] ?? null, (array) ($pair['items'] ?? [])))
            ->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (float) $v)->max();
        $pickupDefault = (float) ($carried('pickup_min_charge') ?: static::companyPickupMinimum());
        $pickup = is_numeric($form['pickup_min_charge'] ?? null) ? (float) $form['pickup_min_charge'] : $pickupDefault;
        // else the company's Drop-off Minimum Charge of Construction Site (Master Data; user, 9 Dec 2026)
        $constructionDefault = (float) ($carried('construction_min_charge') ?? static::companyConstructionMinimum());
        $construction = is_numeric($form['construction_min_charge'] ?? null) ? (float) $form['construction_min_charge'] : $constructionDefault;
        $rm = fn (float $amount) => 'RM '.number_format($amount, 2, '.', '');

        return [
            'pickup' => $pickup,
            'pickup_default' => $pickupDefault,
            'construction' => $construction,
            'construction_default' => $constructionDefault,
            // the wording of each type (user, 29 Oct 2026); then a line per site minimum ticked in section 3
            'lines' => [
                $priceList ? 'Minimum charge Door To Door Service is '.$rm($pickup).' per trip' : 'Minimum charges per pick up '.$rm($pickup),
                ...static::siteNotes($pairs, $form, $priceList, $construction),
            ],
            'surcharge' => 'ADDITIONAL SURCHARGE WILL BE APPLY FOR DELIVERIES TO NON-STANDARD LOCATION, CONSTRUCTION SITE AND OUTSKIRT AREA.',
        ];
    }

    /**
     * The site minimum lines under a quotation ("Minimum charge to construction site RM 80.00 per trip"). Section 3 has
     * a tick in front of each site minimum (user, 8 Dec 2026): a line is printed for a drop-off type that is used in
     * section 2, ticked, and has an amount (Construction Site: the one keyed in, else the default; any other type:
     * the one keyed in). A quotation saved before the ticks ('site_min_note' not in its form) prints the construction
     * site line as it always did.
     *
     * @return list<string>
     */
    /** The company's construction site minimum (Master Data, Drop-off Minimum Charges), else the standard one. */
    public static function companyConstructionMinimum(): float
    {
        return (float) (\App\Domains\MasterData\Models\DropOffMinCharge::minimumFor('construction', \App\Support\CurrentCompany::branchId())
            ?? config('og.quotation.construction_min_charge', 80));
    }

    /**
     * The company's default pick-up minimum (user, 10 Dec 2026): set on Master Data -> Drop-off Minimum Charges, else
     * the standard RM 250.
     */
    public static function companyPickupMinimum(): float
    {
        $own = \App\Support\CurrentCompany::branch()?->pickup_min_charge;

        return (float) (is_numeric($own) && (float) $own > 0 ? $own : config('og.quotation.pickup_min_charge', 250));
    }

    public static function siteNotes(array $pairs, array $form, bool $priceList, float $construction): array
    {
        $rm = fn (float $amount) => 'RM '.number_format($amount, 2, '.', '');
        // "Minimum drop-off charge to shopping centre RM 60.00 per trip" (client via user, 10 Dec 2026: 'drop-off' added)
        $line = fn (string $site, float $amount) => 'Minimum drop-off charge to '.$site.($priceList ? ' is ' : ' ').$rm($amount).' per trip';

        if (! array_key_exists('site_min_note', $form)) {
            return [$line('construction site', $construction)];
        }

        $used = array_unique(array_map(fn ($pair) => (string) (($pair['drop_off_type'] ?? '') ?: 'default'), $pairs));
        $lines = [];

        foreach (\App\Support\DropOffTypes::options() as $type => $label) {
            // only the construction site minimum has a tick (user, 9 Dec 2026): any other type's is printed whenever
            // it has an amount
            // the construction site minimum needs a Construction Site row in section 2 and its tick (user, 10 Dec 2026)
            if ($type === 'default' || ! in_array($type, $used, true) || ($type === 'construction' && empty(((array) $form['site_min_note'])[$type]))) {
                continue;
            }

            // any other type: the one keyed in, else the company's Drop-off Minimum Charge of the type (user, 9 Dec 2026)
            $keyed = ((array) ($form['drop_off_type_min'] ?? []))[$type] ?? null;
            $amount = $type === 'construction' ? $construction : (is_numeric($keyed) ? $keyed : \App\Domains\MasterData\Models\DropOffMinCharge::amountFor($type));

            if (is_numeric($amount) && (float) $amount > 0) {
                $lines[] = $line($type === 'construction' ? 'construction site' : mb_strtolower($label), (float) $amount);
            }
        }

        return $lines;
    }

    /**
     * The drop-off minimums keyed in on the quotation's price rows (section 2), for the result in section 3: one line
     * per drop-off location, drop-off type and amount ("DROP OFF AIR HITAM · SHOPPING CENTRE", 30.00); products of the
     * same location and type with different minimums are each named.
     *
     * @return list<array{label: string, amount: float}>
     */
    public static function dropOffMinimums(array $pairs, bool $parts = false): array
    {
        $rows = [];
        // a product whose minimum is per piece (a cable drum): its amount is the least one piece costs, printed with
        // the product - not a drop-off minimum of the location (client, 21 Dec 2026)
        $perPiece = \App\Domains\MasterData\Models\Uom::query()->withoutGlobalScopes()->where('min_charge_per_piece', true)->pluck('id')->map(fn ($id) => 'uom:'.$id)->all();

        foreach (array_values($pairs) as $pair) {
            $item = (array) (($pair['items'] ?? [])[0] ?? []);
            $amount = ((array) ($item['special'] ?? []))['drop_off_min_charge'] ?? null;

            if (in_array((string) ($item['catalog_key'] ?? ''), $perPiece, true)) {
                continue;
            }

            if (is_numeric($amount) && (float) $amount > 0) {
                $rows[] = [
                    'location' => filled($pair['to_location_id'] ?? null) ? (int) $pair['to_location_id'] : null,
                    'type' => (string) (($pair['drop_off_type'] ?? '') ?: 'default'),
                    'product' => trim((string) ($item['item_name'] ?? '')),
                    'amount' => (float) $amount,
                ];
            }
        }

        $names = Location::query()->withTrashed()->whereIn('id', array_filter(array_column($rows, 'location')))->pluck('name', 'id');
        $amounts = [];

        foreach ($rows as $row) {
            $amounts[$row['location'].'|'.$row['type']][(string) $row['amount']] = true;
        }

        $lines = [];

        foreach ($rows as $row) {
            $several = count($amounts[$row['location'].'|'.$row['type']]) > 1;
            $place = mb_strtoupper((string) ($names[$row['location']] ?? '—'));
            $product = $several && $row['product'] !== '' ? mb_strtoupper($row['product']) : null;
            $label = 'DROP OFF '.$place.' · '.mb_strtoupper((string) (\App\Support\DropOffTypes::options()[$row['type']] ?? \Illuminate\Support\Str::headline($row['type'])))
                .($product ? ' ('.$product.')' : '');
            $lines[$label.'|'.$row['amount']] = ['label' => $label, 'amount' => $row['amount']] + ($parts ? ['place' => $place, 'type' => $row['type'], 'product' => $product] : []);
        }

        return array_values($lines);
    }

    /**
     * The drop-off minimums as lines under the quotation PDF (client, 9 Dec 2026: at the bottom with the other
     * minimum charges, not a row under every product): "Minimum drop-off charge to JOHOR RM 10.00", the drop-off
     * type behind the location when it is not Default, the product when one location has several amounts.
     * Locations with the same minimum share a line ("to JOHOR, MELAKA, SEREMBAN RM 10.00"); a minimum every
     * drop-off location of the quotation has is one short line ("Minimum drop-off charge RM 10.00 per location").
     *
     * @return list<string>
     */
    public static function dropOffNotes(array $pairs): array
    {
        $groups = [];

        foreach (static::dropOffMinimums($pairs, true) as $line) {
            // only the Default drop-off's minimum is a line (user, 9 Dec 2026): a shopping centre's or a construction
            // site's has its own "Minimum charge to ... per trip" line, "to JOHOR BAHRU (SHOPPING CENTRE)" is not printed
            if ($line['type'] !== 'default') {
                continue;
            }

            $type = '';
            // Courier (the quotation's font) has no ≤ or –: written as the product is in the table
            $product = $line['product'] ? ' - '.strtr($line['product'], ['≤' => '<', '≥' => '>', '–' => '-', '—' => '-', '·' => '-']) : '';
            $key = $type.'|'.$product.'|'.$line['amount'];
            $groups[$key] ??= ['type' => $type, 'product' => $product, 'amount' => $line['amount'], 'places' => []];
            $groups[$key]['places'][$line['place']] = true;
        }

        $all = count(array_unique(array_filter(array_column($pairs, 'to_location_id'))));

        return array_values(array_map(function (array $group) use ($groups, $all): string {
            $rm = ' RM '.number_format($group['amount'], 2, '.', '');

            if (count($groups) === 1 && $group['type'] === '' && $group['product'] === '' && $all > 1 && count($group['places']) >= $all) {
                return 'Minimum drop-off charge'.$rm.' per location';
            }

            return 'Minimum drop-off charge to '.implode(', ', array_keys($group['places'])).$group['type'].$group['product'].$rm;
        }, $groups));
    }

    public static function lines(array $pairs, ?array $pickups = null, mixed $pickupMinimum = null): array
    {
        $rows = [];
        $pairs = array_values($pairs);
        $standard = static::companyPickupMinimum();

        // the quotation's own pickups (client, 1 Dec 2026): one line each - the pick-up minimum (the highest the
        // quoted rows carry, else the standard one) plus that pickup's extra charges
        if (filled($pickups)) {
            $carried = collect($pairs)->map(fn ($pair) => (($pair['items'] ?? [])[0] ?? [])['special']['pickup_min_charge'] ?? null)->filter(fn ($v) => is_numeric($v) && (float) $v > 0)->max();
            $names = Location::query()->withTrashed()->whereIn('id', array_filter(array_column($pickups, 'location_id')))->pluck('name', 'id');
            $lines = [];

            foreach (array_values($pickups) as $n => $pickup) {
                $location = filled($pickup['location_id'] ?? null) ? (int) $pickup['location_id'] : null;
                $extra = is_numeric($pickup['extra_charge'] ?? null) ? (float) $pickup['extra_charge'] : 0.0;
                // the pick-up minimum keyed in at the top of section 3 (client, 1 Dec 2026), else the default
                $default = (float) ($carried ?: $standard);
                $minimum = $location ? (is_numeric($pickupMinimum) ? (float) $pickupMinimum : $default) : 0.0;

                if ($location || $extra > 0) {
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
