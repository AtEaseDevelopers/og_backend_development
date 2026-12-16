<?php

namespace App\Domains\MasterData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UomRateTier extends Model
{
    /**
     * One quantity range of a product's price to a destination. customer_code blank = the default price, else the
     * special price of the customer with that AutoCount debtor code; the minimum charges come from the price list row.
     */
    protected $fillable = [
        'uom_id', 'location_id', 'customer_code', 'branch_id', 'drop_off_type', 'pickup_location', 'pickup_location_id', 'pickup_extra_charge',
        'min_qty', 'max_qty', 'price', 'fixed_charge', 'pickup_min_charge', 'construction_min_charge', 'drop_off_min_charge', 'extra_drop_charge',
        'effective_from', 'expires_on', 'source',
    ];

    protected function casts(): array
    {
        return [
            'min_qty' => 'decimal:2',
            'max_qty' => 'decimal:2',
            'price' => 'decimal:2',
            'fixed_charge' => 'decimal:2',
            'pickup_min_charge' => 'decimal:2',
            'pickup_extra_charge' => 'decimal:2',
            'construction_min_charge' => 'decimal:2',
            'drop_off_min_charge' => 'decimal:2',
            'extra_drop_charge' => 'decimal:2',
            'effective_from' => 'date',
            'expires_on' => 'date',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The unit price for a quantity (user, 29 Oct 2026): the range's price, plus its fixed charge spread over the
     * quantity when the range is priced as "(250+4.0X)" (RM 250 + RM 4.00 per unit). A product priced per kg
     * (client, 1 Nov 2026: "Weight * 0.14"): the rate × the piece's weight in kg (null without a weight).
     */
    public function unitPriceFor(float $quantity, ?float $weight = null): ?float
    {
        $each = (float) $this->price;

        if ($this->pricedPerKg()) {
            if ($weight === null || $weight <= 0) {
                return null;
            }

            // a rate per ton (client, 16 Dec 2026): RM 130 / ton × 1,500 kg = RM 195
            $each = round($each * $weight / ($this->pricedPerTon() ? 1000 : 1), 2);
        }

        // a product with a minimum per piece (a cable drum, by its diameter): a piece never costs less than it
        return max(round($each + (float) ($this->fixed_charge ?? 0) / max($quantity, 0.01), 2), (float) $this->minimumPerPiece());
    }

    /** The least one piece costs: the row's Drop-off minimum, for a product whose minimum is per piece; null = none. */
    public function minimumPerPiece(): ?float
    {
        return ($this->uom?->min_charge_per_piece ?? false) && (float) $this->drop_off_min_charge > 0 ? (float) $this->drop_off_min_charge : null;
    }

    /** The product's price is a rate per kg. */
    public function pricedPerKg(): bool
    {
        return (bool) ($this->uom?->priced_per_kg ?? false);
    }

    /** The product's rate is per ton, not per kg. */
    public function pricedPerTon(): bool
    {
        return $this->pricedPerKg() && (bool) ($this->uom?->priced_per_ton ?? false);
    }

    /** How a price by weight was worked out: "1,500 kg × RM 130.00/ton"; without a weight, what to do. */
    public function weightWorking(?float $weight): string
    {
        $unit = $this->pricedPerTon() ? 'ton' : 'kg';

        if (! ($weight > 0)) {
            return 'Priced per '.$unit.' · enter the weight';
        }

        $byWeight = round((float) $this->price * $weight / ($unit === 'ton' ? 1000 : 1), 2);
        $minimum = $this->minimumPerPiece();

        return number_format($weight, 0).' kg × RM '.number_format((float) $this->price, 2).'/'.$unit
            .($minimum !== null && $byWeight < $minimum ? ' = RM '.number_format($byWeight, 2).' · minimum RM '.number_format($minimum, 2).' a piece applies' : '');
    }

    /** "RM 4.00 each", "RM 0.14 per kg", "RM 130.00 per ton", or "RM 250.00 + RM 4.00 each" with a fixed charge. */
    public function priceText(): string
    {
        $each = 'RM '.number_format((float) $this->price, 2).($this->pricedPerTon() ? ' per ton' : ($this->pricedPerKg() ? ' per kg' : ' each'));

        return $this->fixed_charge !== null && (float) $this->fixed_charge > 0 ? 'RM '.number_format((float) $this->fixed_charge, 2).' + '.$each : $each;
    }

    /** "1", "2–9", "20+" */
    public function rangeLabel(): string
    {
        $min = number_format((float) $this->min_qty, 0);

        if ($this->max_qty === null) {
            return $min.'+';
        }

        return (float) $this->max_qty === (float) $this->min_qty ? $min : $min.'–'.number_format((float) $this->max_qty, 0);
    }

    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
