<?php

namespace App\Support;

use App\Domains\Quotation\Actions\UpdateOrderRecords;
use App\Domains\Quotation\Models\Quotation;

class QuotationMatrix
{
    /**
     * @return array{matrix_columns: list<string>, matrix_rows: list<array{item_name: string, catalog_key: ?string, line_type: string, quantity: float, prices: array<string, float|null>}>}
     */
    public function toFormState(Quotation $quotation): array
    {
        $quotation->loadMissing(['destinations', 'lines']);

        $destinations = $quotation->destinations->sortBy('sequence')->values();
        $columns = $destinations->map(fn ($destination) => $this->columnLabel($destination))->filter()->values()->all();

        if ($columns === []) {
            $columns = ['Seremban', 'Melaka', 'Johor'];
        }

        $rows = [];

        foreach ($quotation->lines->sortBy('id') as $line) {
            $destination = $destinations->firstWhere('id', $line->quotation_destination_id);
            $column = $destination ? $this->columnLabel($destination) : $columns[0] ?? 'Rate';
            $rowKey = $line->item_name;
            $lookup = app(QuotationPricingLookup::class);
            $catalogKey = $lookup->resolveCatalogKey($line->item_name);
            $lineType = $lookup->inferLineType($catalogKey, $line->item_name);

            if (! isset($rows[$rowKey])) {
                $rows[$rowKey] = [
                    'line_type' => $lineType,
                    'item_name' => $line->item_name,
                    'catalog_key' => $catalogKey,
                    'quantity' => (float) ($line->quantity ?: 1),
                    'prices' => array_fill_keys($columns, null),
                ];
            }

            if (in_array($column, $columns, true)) {
                // a line without a price yet stays without one
                $rows[$rowKey]['prices'][$column] = $line->unit_price !== null ? (float) $line->unit_price : null;
            }
        }

        return [
            'matrix_columns' => $columns,
            'matrix_rows' => array_values($rows),
        ];
    }

    /** No price entered (a 0 is a price). */
    public static function isBlankPrice(mixed $price): bool
    {
        return $price === null || (is_string($price) && trim($price) === '');
    }

    /**
     * Products of a record kept as a line without a price yet (they are left out of its total): a quotation
     * is not sent or confirmed while one is left.
     *
     * @return list<string>
     */
    public static function unpricedItems(Quotation $quotation): array
    {
        $names = $quotation->lines()->whereNull('unit_price')->whereNull('charge_type')->orderBy('id')->pluck('item_name');

        // products of older records that only come back from the order form (no line yet) are unpriced too
        if ($quotation->portal_enquiry_id && ($enquiry = $quotation->portalEnquiry)) {
            $names = $names->merge(collect(UpdateOrderRecords::payloadItemsWithoutLine($quotation, $enquiry))
                ->map(fn (array $item) => trim((string) ($item['item_name'] ?? '')))
                ->filter());
        }

        return $names->unique()->values()->all();
    }

    /**
     * Section D: rates that differ from the standard price list (or the customer's special price)
     * are overrides. They need a reason and HQ Admin / Branch Manager permission.
     *
     * @param  list<string>  $columns
     * @param  list<array{item_name: string, line_type?: string, quantity?: mixed, prices: array<string, mixed>}>  $rows
     * @return list<array{item: string, destination: string, standard: float, entered: float}>
     */
    public function detectOverrides(?int $customerId, array $columns, array $rows, array $dropOffTypes = []): array
    {
        $lookup = app(QuotationPricingLookup::class);
        $overrides = [];

        foreach ($rows as $row) {
            $itemName = trim((string) ($row['item_name'] ?? ''));

            if ($itemName === '') {
                continue;
            }

            $lineType = $row['line_type'] ?? $lookup->inferLineType($row['catalog_key'] ?? null, $itemName);
            $quantity = $lineType === 'uom' ? max(0.01, (float) ($row['quantity'] ?? 1)) : 1.0;

            foreach (array_filter($columns) as $column) {
                $price = $row['prices'][$column] ?? null;

                if ($price === null || $price === '') {
                    continue;
                }

                $standard = $lookup->lookupForCustomer($customerId, $itemName, $column, $quantity, $dropOffTypes[$column] ?? null, is_numeric($row['weight'] ?? null) ? (float) $row['weight'] : null)['price'] ?? null;

                if ($standard === null) {
                    continue; // nothing to compare against: manual pricing, not an override
                }

                if (abs(round((float) $price, 2) - round((float) $standard, 2)) >= 0.005) {
                    $overrides[] = [
                        'item' => $itemName,
                        'destination' => $column,
                        'standard' => round((float) $standard, 2),
                        'entered' => round((float) $price, 2),
                    ];
                }
            }
        }

        return $overrides;
    }

    /**
     * A keyed total belongs to a line only while it is that line's unit price: total / quantity, to 2 decimals. A
     * quantity or a unit price changed afterwards makes the total the unit price x the quantity again.
     */
    public static function fixedTotalFits(?float $fixed, float $quantity, ?float $unitPrice): bool
    {
        return $fixed !== null && $fixed > 0 && $unitPrice !== null && $quantity > 0
            && abs(round($fixed / $quantity, 2) - $unitPrice) < 0.005;
    }

    protected static function fixedKey(string $itemName, float $quantity, ?float $unitPrice): string
    {
        return $itemName.'|'.number_format($quantity, 2, '.', '').'|'.($unitPrice === null ? '' : number_format($unitPrice, 2, '.', ''));
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array{item_name: string, line_type?: string, quantity?: mixed, prices: array<string, mixed>}>  $rows
     */
    public function sync(Quotation $quotation, array $columns, array $rows): void
    {
        PriceListRates::pricingFrom($quotation->service_type, $quotation->from_location_id);
        // the size entered for a product (L, W, H) is kept when its lines are written again
        $sizes = $quotation->lines()->whereNotNull('dimensions')->pluck('dimensions', 'item_name');
        // a line total keyed in by the staff (client, 6 Dec 2026) stays with its line when the lines are written again
        // by a page that does not send it: the same product, quantity and unit price keep it
        $keptTotals = $quotation->lines()->whereNotNull('fixed_total')->get(['item_name', 'quantity', 'unit_price', 'fixed_total'])
            ->mapWithKeys(fn ($line) => [static::fixedKey((string) $line->item_name, (float) $line->quantity, $line->unit_price !== null ? (float) $line->unit_price : null) => (float) $line->fixed_total])
            ->all();
        $quotation->destinations()->delete();
        $quotation->lines()->delete();

        $columns = collect($columns)->filter()->values()->all();

        if ($columns === []) {
            $columns = ['Seremban', 'Melaka', 'Johor'];
        }

        $destinations = [];
        $destinationTypes = collect($quotation->destination_types ?? [])->keyBy('column');

        foreach ($columns as $index => $column) {
            $typeSetting = $destinationTypes->get($column, []);

            $destinations[$column] = $quotation->destinations()->create([
                'sequence' => $index + 1,
                'consignee_name' => $column,
                'address' => $column,
                'city' => $column,
                'state' => '',
                'drop_off_type' => $typeSetting['drop_off_type'] ?? null,
                'service_type' => $typeSetting['service_type'] ?? $quotation->service_type?->value,
            ]);
        }

        $lookup = app(QuotationPricingLookup::class);
        $subtotal = 0;
        // the lines of each destination, for its minimum charge
        $byColumn = [];

        foreach ($rows as $row) {
            $itemName = trim((string) ($row['item_name'] ?? ''));

            // the minimum charge is worked out below from the lines, never kept from before
            if ($itemName === '' || $itemName === OrderMinimumCharge::LINE || $itemName === OrderMinimumCharge::EXTRA_LINE) {
                continue;
            }

            $lineType = $row['line_type'] ?? $lookup->inferLineType($row['catalog_key'] ?? null, $itemName);
            $quantity = $lineType === 'uom'
                ? max(0.01, (float) ($row['quantity'] ?? 1))
                : 1.0;
            $uom = $lineType === 'uom'
                ? $lookup->resolveUomCode($row['catalog_key'] ?? null, $itemName)
                : null;

            $priced = array_values(array_filter($columns, fn (string $column) => ! static::isBlankPrice($row['prices'][$column] ?? null)));

            // a product without any price yet is still kept: one line on the first column with no unit price
            // (line total 0, so the totals leave it out) until a price is entered
            foreach ($priced !== [] ? $priced : [$columns[0]] as $column) {
                $price = $row['prices'][$column] ?? null;
                $unitPrice = static::isBlankPrice($price) ? null : round((float) $price, 2);
                $lineTotal = $unitPrice !== null ? round($quantity * $unitPrice, 2) : 0.0;
                // the total keyed in (RM 100 for 9 cartons: the unit price is 11.11, and 9 x 11.11 is 99.99): sent by
                // the page with the row, else the one this line had; only while it still is that unit price
                $fixed = array_key_exists('fixed_total', $row)
                    ? (is_numeric($row['fixed_total']) ? round((float) $row['fixed_total'], 2) : null)
                    : ($keptTotals[static::fixedKey($itemName, $quantity, $unitPrice)] ?? null);
                $fixed = static::fixedTotalFits($fixed, $quantity, $unitPrice) ? $fixed : null;
                $lineTotal = $fixed ?? $lineTotal;
                $subtotal += $lineTotal;

                $quotation->lines()->create([
                    'quotation_destination_id' => $destinations[$column]->id,
                    'item_name' => $itemName,
                    'uom' => $uom,
                    'quantity' => $quantity,
                    // the piece's weight in kg (a product priced per kg is priced from it)
                    'weight' => is_numeric($row['weight'] ?? null) ? (float) $row['weight'] : null,
                    // the L, W, H the customer or the admin entered (client, 29 Nov 2026): shown on the documents
                    'dimensions' => array_key_exists('dimensions', $row) ? (filled($row['dimensions']) ? (string) $row['dimensions'] : null) : ($sizes[$itemName] ?? null),
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'fixed_total' => $fixed,
                ]);

                $byColumn[$column][] = ['item_name' => $itemName, 'quantity' => $quantity, 'line_total' => $lineTotal, 'priced' => $unitPrice !== null];
            }
        }

        // a drop-off below its minimum charge (price list: pick-up / construction site / drop-off minimum) is
        // topped up with a "Minimum charge" line
        $minimums = app(OrderMinimumCharge::class);
        // Multiple consignees (user, 10 Nov 2026): the consignees after the first pay the route's extra drop-off charge
        $extraConsignees = max(0, collect((array) ($quotation->stops ?? []))->where('type', \App\Support\OrderStops::DROPOFF)->count() - 1);
        $firstColumn = array_key_first($byColumn);

        foreach ($byColumn as $column => $lines) {
            $typeSetting = $destinationTypes->get($column, []);
            $minimum = $minimums->forDestination(
                $quotation->customer_id ? (int) $quotation->customer_id : null,
                (string) $column,
                $typeSetting['drop_off_type'] ?? null,
                $typeSetting['service_type'] ?? $quotation->service_type?->value,
                $lines,
                $column === $firstColumn ? $extraConsignees : 0,
                // the order's own company (an order from the portal has no company being viewed)
                $quotation->company_id ? \App\Domains\MasterData\Models\Company::query()->whereKey($quotation->company_id)->value('branch_id') : null,
            );

            if ($minimum['extra_total'] > 0) {
                $quotation->lines()->create([
                    'quotation_destination_id' => $destinations[$column]->id,
                    'item_name' => OrderMinimumCharge::EXTRA_LINE,
                    'charge_type' => 'extra_drop',
                    'uom' => null,
                    'quantity' => $minimum['extra_count'],
                    'unit_price' => $minimum['extra_unit'],
                    'line_total' => $minimum['extra_total'],
                    'handling_notes' => $minimum['extra_note'],
                ]);
                $subtotal += $minimum['extra_total'];
            }

            // "No minimum charge" on this drop-off (who holds "orders.below_minimum"): no top-up line
            if ($minimum['top_up'] > 0 && empty($typeSetting['no_minimum'])) {
                $quotation->lines()->create([
                    'quotation_destination_id' => $destinations[$column]->id,
                    'item_name' => OrderMinimumCharge::LINE,
                    'charge_type' => 'minimum',
                    'uom' => null,
                    'quantity' => 1,
                    'unit_price' => $minimum['top_up'],
                    'line_total' => $minimum['top_up'],
                    'handling_notes' => $minimum['note'],
                ]);
                $subtotal += $minimum['top_up'];
            }
        }

        // extra charges keyed on the order (forklift, manpower; client, 21 Dec 2026): a line each, after the minimum
        // charge was worked out, so they never count towards it
        foreach (OrderMinimumCharge::cleanCharges($destinationTypes->get($columns[0], [])['extra_charges'] ?? []) as $charge) {
            $quotation->lines()->create([
                'quotation_destination_id' => $destinations[$columns[0]]->id,
                'item_name' => $charge['name'],
                'charge_type' => 'extra',
                'uom' => null,
                'quantity' => 1,
                'unit_price' => $charge['amount'],
                'line_total' => $charge['amount'],
            ]);
            $subtotal += $charge['amount'];
        }

        // SST for a customer ticked "Charge SST" (user, 3 Nov 2026), at the system rate on everything above
        $tax = static::sstFor($quotation->customer, (float) $subtotal);

        $quotation->update([
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'total_amount' => round($subtotal + $tax, 2),
        ]);
    }

    /** The SST on an amount for a customer: the system rate when the customer is ticked "Charge SST", else 0. */
    public static function sstFor(?\App\Domains\MasterData\Models\Customer $customer, float $amount): float
    {
        return $customer?->charges_sst ? round($amount * static::sstRate() / 100, 2) : 0.0;
    }

    public static function sstRate(): float
    {
        return (float) config('og.sst_rate', 6);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<array{item_name: string, line_type?: string, quantity?: mixed, prices: array<string, mixed>}>  $rows
     * @return array{destinations: list<string>, rows: list<array{label: string, sub: ?string, prices: list<mixed>}>}
     */
    public function preview(array $columns, array $rows): array
    {
        $columns = collect($columns)->filter()->values()->all();

        if ($columns === []) {
            $columns = ['Seremban', 'Melaka', 'Johor'];
        }

        $matrixRows = [];

        foreach ($rows as $row) {
            $label = trim((string) ($row['item_name'] ?? ''));

            if ($label === '') {
                continue;
            }

            $lineType = $row['line_type'] ?? 'item';
            $quantity = $lineType === 'uom' ? max(0.01, (float) ($row['quantity'] ?? 1)) : 1.0;
            $prices = [];

            foreach ($columns as $column) {
                $unitPrice = $row['prices'][$column] ?? null;

                if (! filled($unitPrice)) {
                    $prices[] = null;

                    continue;
                }

                $prices[] = $lineType === 'uom' && $quantity !== 1.0
                    ? round((float) $unitPrice * $quantity, 2)
                    : $unitPrice;
            }

            $sub = null;

            if ($lineType === 'uom' && $quantity !== 1.0) {
                $sub = 'Qty '.number_format($quantity, 0).' @ range tier rate';
            }

            $matrixRows[] = [
                'label' => $label,
                'sub' => $sub,
                'prices' => $prices,
            ];
        }

        return [
            'destinations' => $columns,
            'rows' => $matrixRows,
        ];
    }

    private function columnLabel($destination): string
    {
        return trim((string) ($destination->city ?: $destination->consignee_name ?: $destination->address));
    }
}
