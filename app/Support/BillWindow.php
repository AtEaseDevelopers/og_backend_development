<?php

namespace App\Support;

use App\Domains\Billing\Actions\IssueCreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\CsnStatus;
use App\Enums\InvoiceStatus;
use Illuminate\Support\Collection;

/**
 * The 3 days of a bill (client, via user 14 Dec 2026). A Cash Bill / invoice goes to LHDN when it is issued and can be
 * changed there for 3 days (done by the user in the LHDN system, not here). So within 3 days of the bill a void or a
 * lower total changes the bill itself and no Credit Note is made; after 3 days the bill is fixed and its value is only
 * adjusted with a Credit Note - asked for in the window ("Create credit note?"), never made by itself.
 */
class BillWindow
{
    public const DAYS = 3;

    /** The bill can no longer be changed: more than 3 days since it was issued. */
    public static function locked(Invoice $bill): bool
    {
        $issued = $bill->created_at ?? $bill->invoice_date;

        return $issued !== null && $issued->copy()->addDays(self::DAYS)->isPast();
    }

    /**
     * The issued bills of an order: its own, the ones linked to it, and the ones of its CSNs.
     *
     * @return Collection<int, Invoice>
     */
    public static function billsOf(Quotation $order): Collection
    {
        $bills = Invoice::query()->withoutGlobalScopes()
            ->where(fn ($q) => $q->where('quotation_id', $order->id)->orWhereHas('quotations', fn ($w) => $w->where('quotations.id', $order->id)))
            ->whereNotIn('status', [InvoiceStatus::Cancelled->value, InvoiceStatus::Draft->value])
            ->get();

        foreach ($order->consignmentNotes()->where('status', '!=', CsnStatus::Cancelled->value)->get() as $csn) {
            $bill = IssueCreditNote::invoiceOf($csn);

            if ($bill && $bill->status !== InvoiceStatus::Draft->value) {
                $bills->push($bill);
            }
        }

        return $bills->unique('id')->values();
    }

    /** One of the order's bills is older than 3 days: the window asks "Create credit note?". */
    public static function orderLocked(Quotation $order): bool
    {
        return static::billsOf($order)->contains(fn (Invoice $bill) => static::locked($bill));
    }
}
