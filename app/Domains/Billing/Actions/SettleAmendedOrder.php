<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\CustomerCredit;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Quotation\Models\Quotation;
use App\Models\User;
use App\Support\BillWindow;

/**
 * A billed order whose total went down on Edit order (client, via user 14 Dec 2026; a Credit Note was made by itself):
 *   - its Cash Bill within 3 days: the bill itself takes the new amounts (the user updates LHDN in the LHDN system);
 *   - its bill older than 3 days: a Credit Note for the difference only when the user ticked "Create credit note";
 *   - what was paid over the new total (paid RM 100, now RM 80): a draft Refund Note when the user ticked "Create
 *     refund note", else it is the customer's extra money for another order (CustomerCredit), shown on Create order.
 */
class SettleAmendedOrder
{
    public function __construct(private IssueCreditNote $creditNotes, private CreateRefundNote $refunds) {}

    /** @return list<string> what was done, for the order's activity entry */
    public function execute(Quotation $order, User $actor, float $oldTotal, bool $creditNote, bool $refundNote): array
    {
        $done = [];

        // what the order's bills come to over what they should (this order and the other live orders on them)
        $bills = BillWindow::billsOf($order)->filter(fn (Invoice $bill) => in_array($bill->type, ['cash_bill', 'cod'], true))->sortByDesc('id')->values();
        $bills->each->loadMissing('quotations');
        $others = $bills->flatMap->quotations->unique('id')
            ->reject(fn ($other) => (int) $other->id === (int) $order->id || in_array($other->status, [\App\Enums\QuotationStatus::Cancelled, \App\Enums\QuotationStatus::Superseded], true));
        $worth = (float) $order->total_amount + (float) $others->sum('total_amount');
        $excess = round($bills->sum(fn (Invoice $bill) => IssueCreditNote::creditable($bill)) - $worth, 2);

        // the bills within their 3 days are changed themselves, the newest first: cancelled when all of it is over,
        // else brought down (the only bill of a CSN takes the CSN's amounts and lines again)
        foreach ($bills as $bill) {
            if ($excess < 0.01) {
                break;
            }

            if (BillWindow::locked($bill)) {
                continue;
            }

            $part = round(min($excess, IssueCreditNote::creditable($bill)), 2);

            if ($part < 0.01) {
                continue;
            }

            if ($part >= (float) $bill->total_amount - 0.005) {
                $bill->update(['status' => \App\Enums\InvoiceStatus::Cancelled->value]);
                $done[] = 'Bill '.$bill->number.' cancelled';
            } elseif ($bills->count() === 1 && $bill->type === 'cash_bill' && $bill->consignment_note_id && static::rebuild($bill)) {
                $done[] = 'Cash Bill '.$bill->number.' changed to RM '.number_format((float) $bill->fresh()->total_amount, 2);
            } else {
                $this->reduce($bill, $part);
                $done[] = 'Bill '.$bill->number.' changed to RM '.number_format((float) $bill->fresh()->total_amount, 2);
            }

            $excess = round($excess - $part, 2);
        }

        // what is left is on bills older than 3 days: a Credit Note only when asked for
        $notes = $creditNote && $excess >= 0.01 ? $this->creditNotes->forAmendedOrder($order, $actor, $oldTotal, true, $excess) : [];

        foreach ($notes as $note) {
            $done[] = 'Credit Note '.$note->number.' RM '.number_format((float) $note->total_amount, 2).' against '.$note->invoice?->number;
        }

        // paid over the new total, less what was already set aside or refunded for this order
        $received = (float) $order->payments()->where('status', '!=', 'cancelled')->sum('amount');
        $over = round($received - (float) $order->total_amount
            - (float) CustomerCredit::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->sum('amount')
            - (float) RefundNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->where('status', '!=', 'cancelled')->sum('amount'), 2);

        if ($over < 0.01 || ! $order->customer_id) {
            return $done;
        }

        if (! $refundNote) {
            CustomerCredit::query()->create([
                'company_id' => $order->company_id,
                'source_branch_id' => $order->branch_id,
                'customer_id' => $order->customer_id,
                'quotation_id' => $order->id,
                'amount' => $over,
                'status' => CustomerCredit::OPEN,
                'reason' => 'Order '.$order->orderNumber().' amended: total RM '.number_format($oldTotal, 2).' → RM '.number_format((float) $order->total_amount, 2),
                'created_by' => $actor->id,
            ]);
            $done[] = 'RM '.number_format($over, 2).' paid over the new total kept as the customer\'s extra money';

            return $done;
        }

        $remarks = 'Order '.$order->orderNumber().' amended: total RM '.number_format($oldTotal, 2).' → RM '.number_format((float) $order->total_amount, 2);
        $left = $over;

        foreach ($notes as $note) {
            $amount = round(min((float) $note->total_amount, $left), 2);

            if ($amount > 0) {
                $refund = $this->refunds->manual(['customer_id' => $note->customer_id, 'source' => 'c:'.$note->id, 'amount' => $amount, 'remarks' => $remarks], $actor, (int) $order->branch_id);
                $done[] = 'Refund Note '.$refund->number.' RM '.number_format($amount, 2).' (draft)';
                $left = round($left - $amount, 2);
            }
        }

        // no Credit Note (the bill was changed, or none was asked for): the refund is for the payment
        if ($left >= 0.01 && ($payment = $order->payments()->where('status', '!=', 'cancelled')->whereNotNull('customer_id')->latest('id')->first())) {
            $refund = $this->refunds->manual(['customer_id' => $payment->customer_id, 'source' => 'p:'.$payment->id, 'amount' => $left, 'remarks' => $remarks], $actor, (int) $order->branch_id);
            $done[] = 'Refund Note '.$refund->number.' RM '.number_format($left, 2).' (draft)';
        }

        return $done;
    }

    /** The bill is brought down by an amount: its totals and lines in proportion. */
    private function reduce(Invoice $bill, float $part): void
    {
        $total = (float) $bill->total_amount;
        $ratio = $total > 0 ? ($total - $part) / $total : 0;

        foreach ($bill->lines as $line) {
            $line->update(['amount' => round((float) $line->amount * $ratio, 2)]);
        }

        $tax = round((float) $bill->tax_amount * $ratio, 2);
        $bill->update([
            'tax_amount' => $tax,
            'rounding_amount' => 0,
            'subtotal' => round($total - $part - $tax, 2),
            'total_amount' => round($total - $part, 2),
        ]);
        IssueCreditNote::refreshInvoice($bill->fresh());
    }

    /** The Cash Bill takes its CSN's amounts and lines again (as GenerateCashBillInvoice builds it). */
    public static function rebuild(Invoice $bill): bool
    {
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->with('lines')->find($bill->consignment_note_id);

        if (! $csn || abs((float) $bill->total_amount - round((float) $csn->total_amount, 2)) < 0.005) {
            return false;
        }

        $bill->lines()->delete();

        foreach ($csn->lines as $line) {
            $bill->lines()->create([
                'consignment_note_id' => $csn->id,
                'description' => \App\Support\ItemLabel::of($line).' x '.$line->quantity,
                'amount' => $line->line_total,
            ]);
        }

        $bill->update([
            'subtotal' => (float) $csn->subtotal,
            'tax_amount' => (float) $csn->tax_amount,
            'rounding_amount' => round((float) $csn->rounding_amount, 2),
            'total_amount' => round((float) $csn->total_amount, 2),
        ]);
        IssueCreditNote::refreshInvoice($bill->fresh());

        return true;
    }
}
