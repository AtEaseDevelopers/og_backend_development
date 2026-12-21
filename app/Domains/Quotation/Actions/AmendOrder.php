<?php

namespace App\Domains\Quotation\Actions;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Quotation\Models\Quotation;
use App\Domains\Quotation\Models\QuotationStatusLog;
use App\Enums\CsnStatus;
use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\OrderType;
use App\Enums\QuotationStatus;
use App\Models\User;
use App\Services\DocumentNumberingService;
use App\Support\Permissions;
use App\Support\QuotationMatrix;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Amend an order after it is confirmed (client, 26 Nov 2026): an admin with 'Amend a confirmed order' edits it on
 * Edit order like any other - items added or changed, the consignee, the address - and its CSN follows (same CSN
 * number). A Cash order whose total went up: its Cash Bill within 3 days takes the new amount, an older one stays and a
 * Debit Note is issued for the difference (settleBalance; client, 17 Dec 2026). A total that went down: SettleAmendedOrder.
 */
class AmendOrder
{
    public function __construct(private DocumentNumberingService $numbering) {}

    /** May this record be amended now: confirmed (or its CSN created), the latest version, nothing delivered yet. */
    public static function amendable(Quotation $order, ?User $user = null): bool
    {
        // an order whose Cash Bill is paid: only with an approval (OrderEditRequest; user, 12 Dec 2026)
        return static::amendableState($order) && \App\Domains\Quotation\Models\OrderEditRequest::allowed($order, $user);
    }

    /** The record itself can be amended (whoever asks): confirmed, the latest version, nothing delivered, one CSN. */
    public static function amendableState(Quotation $order): bool
    {
        $status = $order->status instanceof QuotationStatus ? $order->status : QuotationStatus::tryFrom((string) $order->status);

        return in_array($status, [QuotationStatus::Accepted, QuotationStatus::Confirmed, QuotationStatus::Converted], true)
            && $order->isLatestVersion()
            && ! $order->consignmentNotes()->whereIn('status', [CsnStatus::Delivered->value, CsnStatus::Cancelled->value])->exists()
            // an order with several CSNs (one per consignee / per lorry) is not amended: its CSNs would not follow
            && $order->consignmentNotes()->count() <= 1;
    }

    /** The order's CSN takes what was changed on the record: parties, addresses, DO number, lines and amounts. */
    public function syncCsn(Quotation $order): void
    {
        $order->refresh()->load(['lines', 'destinations', 'customer', 'toLocation']);
        $csns = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->where('status', '!=', CsnStatus::Cancelled->value)->get();

        // one CSN a record (a record priced for several areas is not amended - see UpdateOrderRecords::lockInfo)
        if ($csns->count() !== 1) {
            return;
        }

        $csn = $csns->first();
        $destination = $order->destinations->sortBy('sequence')->first();
        $subtotal = round((float) $order->lines->sum('line_total'), 2);
        $tax = QuotationMatrix::sstFor($order->customer, $subtotal);

        DB::transaction(function () use ($csn, $order, $destination, $subtotal, $tax): void {
            $csn->update([
                'quotation_destination_id' => $destination?->id,
                'customer_do_number' => $order->customer_do_number ?: (\App\Support\OrderStops::doNumbers($order->stops)[0] ?? $csn->customer_do_number),
                'stops' => $order->stops ?: null,
                'other_do_numbers' => array_slice(\App\Support\OrderStops::doNumbers($order->stops), 1) ?: null,
                'remarks' => UpdateOrderRecords::instructionsFromNotes($order->notes) ?: null,
                'consignor_name' => $order->consignor_name ?? $csn->consignor_name,
                'consignor_address' => $order->pickup_location ?: $csn->consignor_address,
                'consignor_phone' => $order->consignor_pic_phone,
                'consignee_name' => $order->consignee_name ?: $destination?->consignee_name,
                'consignee_pic' => $order->consignee_pic_name ?: $destination?->consignee_pic,
                'consignee_phone' => $order->consignee_pic_phone ?: $destination?->consignee_phone,
                'delivery_address' => $order->drop_off_location ?: ($order->consignee_address ?: $csn->delivery_address),
                'delivery_city' => $order->toLocation?->name ?? $destination?->city,
                'from_location_id' => $order->from_location_id,
                'to_location_id' => $order->to_location_id,
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'total_amount' => round($subtotal + $tax, 2),
            ]);

            $csn->lines()->delete();

            foreach ($order->lines as $line) {
                $csn->lines()->create([
                    'item_name' => $line->item_name,
                    'charge_type' => $line->charge_type,
                    'uom' => $line->uom,
                    'quantity' => $line->quantity,
                    'weight' => $line->weight,
                    'dimensions' => $line->dimensions,
                    'unit_price' => $line->unit_price ?? 0,
                    'line_total' => $line->line_total,
                ]);
            }

            // a COD order not paid yet: its Proforma follows, so the amount collected is the new one
            $proforma = $order->proformaInvoice;

            if ($order->orderType() === OrderType::Cod && $proforma && (float) $proforma->paid_amount <= 0) {
                // the CSN's total, rounded as a COD amount is (client, 9 Dec 2026)
                $proforma->update(['subtotal' => $subtotal, 'tax_amount' => $tax, 'total_amount' => (float) $csn->total_amount]);
            }
        });
    }

    /**
     * What a Cash order still has to pay after an amend: its total less the Cash Bills issued for it. Null when it is
     * not a Cash order with a Cash Bill, or nothing more is due.
     *
     * @return array{balance: float, billed: float, total: float, first: Invoice}|null
     */
    public static function cashBalance(Quotation $order): ?array
    {
        if ($order->orderType() !== OrderType::Cash) {
            return null;
        }

        $bills = $order->invoices()->where('type', 'cash_bill')->where('status', '!=', InvoiceStatus::Cancelled->value)->orderBy('id')->get();

        if ($bills->isEmpty()) {
            return null;
        }

        $total = round((float) $order->total_amount, 2);
        $billed = round((float) $bills->sum('total_amount'), 2);
        $balance = round($total - $billed, 2);

        return $balance >= 0.01 ? ['balance' => $balance, 'billed' => $billed, 'total' => $total, 'first' => $bills->first()] : null;
    }

    /**
     * A Cash order whose total went up after its Cash Bill (client, 17 Dec 2026; a second Cash Bill was issued):
     *   - the Cash Bill within 3 days: the bill itself takes the new amount (RM 300 -> RM 320);
     *   - the Cash Bill older than 3 days: it stays, a Debit Note is issued for the difference (RM 20).
     * Either way the difference is then collected from the customer (balanceToCollect).
     *
     * @return array{invoice: Invoice, debit_note: bool, balance: float, remarks: string}|null
     */
    public function settleBalance(Quotation $order, User $actor): ?array
    {
        $due = static::cashBalance($order);

        if (! $due) {
            return null;
        }

        return DB::transaction(function () use ($order, $actor, $due): array {
            $bills = $order->invoices()->where('type', 'cash_bill')->where('status', '!=', InvoiceStatus::Cancelled->value)->orderByDesc('id')->get();
            $open = $bills->first(fn (Invoice $bill) => ! \App\Support\BillWindow::locked($bill));
            $first = $due['first'];
            $balance = $due['balance'];

            if ($open) {
                // the only bill of a CSN takes the CSN's amounts and lines again; else the difference is one more line
                $rebuilt = $bills->count() === 1 && $open->consignment_note_id && \App\Domains\Billing\Actions\SettleAmendedOrder::rebuild($open)
                    && abs((float) $open->fresh()->total_amount - $due['total']) < 0.005;

                if (! $rebuilt) {
                    $open->refresh();
                    $tax = static::taxOf($open, $balance);
                    $open->lines()->create([
                        'description' => 'Balance of order '.$order->number.' after amendment',
                        'amount' => round($balance - $tax, 2),
                    ]);
                    $open->update([
                        'subtotal' => round((float) $open->subtotal + $balance - $tax, 2),
                        'tax_amount' => round((float) $open->tax_amount + $tax, 2),
                        'total_amount' => round((float) $open->total_amount + $balance, 2),
                    ]);
                }

                \App\Domains\Billing\Actions\IssueCreditNote::refreshInvoice($open->fresh());
                $invoice = $open->fresh();
                $remarks = ($invoice->isDebitNote() ? 'Debit Note ' : 'Cash Bill ').$invoice->number.' changed to RM '.number_format((float) $invoice->total_amount, 2).' (RM '.number_format($balance, 2).' more)';
            } else {
                $branch = $order->branch ?? $first->sourceBranch;
                $tax = static::taxOf($first, $balance);
                $invoice = Invoice::query()->create([
                    'number' => $this->numbering->next($branch, DocumentType::DebitNote),
                    'company_id' => $order->company_id,
                    'source_branch_id' => $first->source_branch_id,
                    'customer_id' => $order->customer_id,
                    'quotation_id' => $order->id,
                    'debit_of_invoice_id' => $first->id,
                    'type' => 'cash_bill',
                    'billing_month' => now()->format('Y-m'),
                    'status' => InvoiceStatus::Outstanding->value,
                    'subtotal' => round($balance - $tax, 2),
                    'tax_amount' => $tax,
                    'rounding_amount' => 0,
                    'total_amount' => $balance,
                    'invoice_date' => now()->toDateString(),
                    'due_date' => now()->toDateString(),
                ]);
                $invoice->lines()->create([
                    'description' => 'Balance of order '.$order->number.' · refer to Cash Bill '.$first->number,
                    'amount' => round($balance - $tax, 2),
                ]);

                // the Cash Bill had a valid e-invoice: the Debit Note goes to LHDN too, referring to it
                if ($first->einvoiceSubmission?->status === 'valid') {
                    try {
                        app(\App\Domains\Integration\Actions\SubmitEinvoice::class)->execute($invoice, $actor, 'auto', $first->einvoiceSubmission->buyer_info);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }

                $remarks = 'Debit Note '.$invoice->number.' issued for RM '.number_format($balance, 2).' (refer to Cash Bill '.$first->number.', older than '.\App\Support\BillWindow::DAYS.' days)';
            }

            QuotationStatusLog::query()->create([
                'quotation_id' => $order->id,
                'from_status' => $order->status->value,
                'to_status' => $order->status->value,
                'user_id' => $actor->id,
                'remarks' => $remarks,
            ]);

            return ['invoice' => $invoice, 'debit_note' => $invoice->isDebitNote(), 'balance' => $balance, 'remarks' => $remarks];
        });
    }

    /**
     * What a Cash order's bills still wait for after an amend: the newest Cash Bill / Debit Note not fully paid.
     *
     * @return array{balance: float, invoice: Invoice, total: float}|null
     */
    public static function balanceToCollect(Quotation $order): ?array
    {
        if ($order->orderType() !== OrderType::Cash) {
            return null;
        }

        $bills = $order->invoices()->where('type', 'cash_bill')
            ->whereNotIn('status', [InvoiceStatus::Cancelled->value, InvoiceStatus::Draft->value, InvoiceStatus::Paid->value])
            ->orderByDesc('id')->get();

        foreach ($bills as $bill) {
            $paid = (float) \App\Domains\Billing\Models\Payment::query()->where('invoice_id', $bill->id)->where('status', 'completed')->sum('amount');
            $balance = round(\App\Domains\Billing\Actions\IssueCreditNote::creditable($bill) - $paid, 2);

            if ($balance >= 0.01) {
                return ['balance' => $balance, 'invoice' => $bill, 'total' => round((float) $bill->total_amount, 2)];
            }
        }

        return null;
    }

    /** The tax inside an amount, in the bill's own proportion. */
    private static function taxOf(Invoice $bill, float $amount): float
    {
        return (float) $bill->total_amount > 0 ? round($amount * (float) $bill->tax_amount / (float) $bill->total_amount, 2) : 0.0;
    }
}
