<?php

namespace App\Support;

use App\Enums\DropOffType;
use App\Enums\ServiceType;

/**
 * The minimum charge of one order record's drop-off, from the client's price list rows of its products
 * (19 Oct 2026, applied automatically): the drop-off minimum of the route; for a Construction Site drop-off the
 * construction site minimum; for a Pick Up (collected from the consignor) the pick-up minimum. The highest one
 * applies; when the record's total is below it, a "Minimum charge" line tops it up (QuotationMatrix::sync).
 *
 * The company's Drop-off Minimum Charges (Master Data; user, 9 Dec 2026) join in: a Construction Site drop-off whose
 * price rows carry no construction site minimum takes the company's one, and any other type (Shopping Centre,
 * Hospital...) takes the company's minimum of that type. A type at RM 0 adds nothing.
 */
class OrderMinimumCharge
{
    public const LINE = 'Minimum charge';

    /**
     * Extra drop-off charge (user, 10 Nov 2026): a record with Multiple consignees pays the route's "Extra Drop-Off
     * Charge" (price list row) once for each consignee after the first; a route without one adds nothing.
     */
    public const EXTRA_LINE = 'Extra drop-off charge';

    /**
     * Extra charges of an order record (client, 21 Dec 2026: forklift, manpower ... no fixed amount, keyed on the
     * order): a name and an amount each. Added on top of the record, never counted towards its minimum charge.
     *
     * @return list<array{name: string, amount: float}>
     */
    public static function cleanCharges(mixed $charges): array
    {
        return collect(is_array($charges) ? $charges : [])
            ->filter(fn ($c) => is_array($c) && filled($c['name'] ?? null) && is_numeric($c['amount'] ?? null) && (float) $c['amount'] > 0)
            ->map(fn (array $c) => ['name' => mb_substr(trim((string) $c['name']), 0, 60), 'amount' => round((float) $c['amount'], 2)])
            ->values()->all();
    }

    private const LABELS = [
        'pickup' => 'Pick-up minimum',
        'construction' => 'Construction site minimum',
        'drop_off' => 'Drop-off minimum',
    ];

    public function __construct(private QuotationPricingLookup $lookup) {}

    /**
     * @param  list<array{item_name: string, quantity: float, line_total: float, priced: bool}>  $lines  the record's lines to this destination
     * @param  int  $extraConsignees  the consignees after the first (Multiple consignees)
     * @return array{minimum: float, label: ?string, subtotal: float, top_up: float, pending: bool, note: ?string, extra_count: int, extra_unit: float, extra_total: float, extra_note: ?string}
     */
    public function forDestination(?int $customerId, string $location, ?string $dropOffType, ?string $serviceType, array $lines, int $extraConsignees = 0, ?int $branchId = null): array
    {
        $minimums = ['pickup' => 0.0, 'construction' => 0.0, 'drop_off' => 0.0, 'type' => 0.0];
        $labels = self::LABELS + ['type' => (\App\Support\DropOffTypes::label((string) $dropOffType)).' minimum'];
        $extraUnit = 0.0;
        $subtotal = 0.0;
        $pending = false;
        $construction = $dropOffType === DropOffType::Construction->value;
        $pickup = ($serviceType ?: ServiceType::Pickup->value) === ServiceType::Pickup->value;

        foreach ($lines as $line) {
            $subtotal += (float) $line['line_total'];
            $pending = $pending || ! $line['priced'];
            $tier = $this->lookup->rateTierFor($customerId, $line['item_name'], $location, max(0.01, (float) $line['quantity']), $dropOffType);

            if (! $tier) {
                continue;
            }

            $minimums['drop_off'] = max($minimums['drop_off'], (float) $tier->drop_off_min_charge);
            $extraUnit = max($extraUnit, (float) $tier->extra_drop_charge);

            if ($construction) {
                $minimums['construction'] = max($minimums['construction'], (float) $tier->construction_min_charge);
            }

            if ($pickup) {
                // a special price kept for a pickup (client, 1 Dec 2026): its pick-up minimum plus that pickup's extra
                // charges - RM 250 + RM 200 = RM 450 from Air Hitam. The order is topped up to it; whether the extra
                // charges are also added to an order above it awaits the client's answer.
                $minimums['pickup'] = max($minimums['pickup'], (float) $tier->pickup_min_charge + (float) ($tier->pickup_extra_charge ?? 0));
            }
        }

        // the company's Drop-off Minimum Charges (user, 9 Dec 2026)
        $typeMinimum = \App\Domains\MasterData\Models\DropOffMinCharge::amountFor($dropOffType, $branchId);

        if ($construction) {
            $minimums['construction'] = $minimums['construction'] > 0 ? $minimums['construction'] : $typeMinimum;
        } else {
            $minimums['type'] = $typeMinimum;
        }

        $minimum = max($minimums);
        $key = $minimum > 0 ? array_search($minimum, $minimums, true) : null;
        $subtotal = round($subtotal, 2);
        // no top-up while a product still has no price (the total is not known yet)
        $topUp = ! $pending && $minimum > $subtotal + 0.005 ? round($minimum - $subtotal, 2) : 0.0;

        $extraCount = max(0, $extraConsignees);
        $extraTotal = $extraUnit > 0 && $extraCount > 0 ? round($extraUnit * $extraCount, 2) : 0.0;

        return [
            'extra_count' => $extraTotal > 0 ? $extraCount : 0,
            'extra_unit' => $extraTotal > 0 ? $extraUnit : 0.0,
            'extra_total' => $extraTotal,
            'extra_note' => $extraTotal > 0
                ? $extraCount.' more consignee'.($extraCount > 1 ? 's' : '').' × RM '.number_format($extraUnit, 2)
                : null,
            'minimum' => $minimum,
            // which minimum it is: pickup, drop_off, construction or type
            'kind' => $key ?: null,
            'label' => $key ? $labels[$key] : null,
            'subtotal' => $subtotal,
            'top_up' => $topUp,
            'pending' => $pending,
            'note' => $topUp > 0
                ? $labels[$key].' RM '.number_format($minimum, 2).' · products RM '.number_format($subtotal, 2)
                : null,
        ];
    }
}
