<?php

namespace App\Support;

use App\Enums\OrderType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The company's rounding of an amount paid in cash (client, 9 Dec 2026), for Cash Bill and COD only - a Term invoice
 * is never rounded. The total goes to 10 sen by its last sen digit: 1 to 7 sen down, 8 and 9 sen up.
 *
 *   RM 20.05 → RM 20.00 (Rounding -0.05)   RM 20.07 → RM 20.00 (Rounding -0.07)   RM 20.08 → RM 20.10 (Rounding +0.02)
 *
 * The rounding is kept on the order record and on its CSN (rounding_amount): total_amount is the amount to pay, and
 * the charges before tax stay total - tax - rounding. Orders made before the rule (config og.rounding.from) keep
 * their amounts.
 */
class CashRounding
{
    public static function round(float $amount): float
    {
        $sen = (int) round($amount * 100);
        $last = $sen % 10;

        return ($last <= 7 ? $sen - $last : $sen + (10 - $last)) / 100;
    }

    public static function appliesTo(mixed $orderType): bool
    {
        $type = $orderType instanceof OrderType ? $orderType : OrderType::tryFrom((string) $orderType);

        return in_array($type, [OrderType::Cash, OrderType::Cod], true);
    }

    /** Was a record made on or after the day the rule started? */
    public static function inForce(mixed $createdAt): bool
    {
        $from = config('og.rounding.from');

        return ! $from || ! $createdAt || Carbon::parse($createdAt)->gte(Carbon::parse($from)->startOfDay());
    }

    /**
     * Called while an order record or a CSN is saved: when its amounts or its payment term change, the total is
     * rounded (Cash, COD) or put back to the sen (Term). The total written by the caller is the amount before
     * rounding; when only the payment term changes it is the stored total less the stored rounding.
     */
    public static function apply(Model $record, mixed $createdAt): void
    {
        if (! $record->isDirty(['subtotal', 'tax_amount', 'total_amount', 'order_type']) || ! static::inForce($createdAt)) {
            return;
        }

        $raw = $record->isDirty('total_amount') || ! $record->exists
            ? round((float) $record->total_amount, 2)
            : round((float) $record->total_amount - (float) $record->rounding_amount, 2);
        $total = static::appliesTo($record->order_type) ? static::round($raw) : $raw;

        $record->rounding_amount = round($total - $raw, 2);
        $record->total_amount = $total;
    }
}
