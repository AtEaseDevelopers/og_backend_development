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
 * number). A Cash order whose total went up gets a Cash Bill for the balance, referring to the first one; a billed
 * order whose total went down gets a Credit Note for the difference (IssueCreditNote::forAmendedOrder, user 10 Dec 2026).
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

    /** A Cash Bill for the balance, referring to the order's first Cash Bill; it is paid like any other. */
    public function issueBalanceBill(Quotation $order, User $actor): Invoice
    {
        $due = static::cashBalance($order);

        if (! $due) {
            throw new InvalidArgumentException('Nothing more to bill on '.$order->number.'.');
        }

        return DB::transaction(function () use ($order, $actor, $due): Invoice {
            $branch = $order->branch ?? $due['first']->sourceBranch;
            $first = $due['first'];
            $subtotalShare = (float) $order->total_amount > 0 ? $due['balance'] * (float) $order->total_amount / $due['total'] : $due['balance'];

            $invoice = Invoice::query()->create([
                'number' => $this->numbering->next($branch, DocumentType::CashBill),
                'company_id' => $order->company_id,
                'source_branch_id' => $first->source_branch_id,
                'customer_id' => $order->customer_id,
                'quotation_id' => $order->id,
                'type' => 'cash_bill',
                'billing_month' => now()->format('Y-m'),
                'status' => InvoiceStatus::Outstanding->value,
                'subtotal' => $due['balance'],
                'tax_amount' => 0,
                'rounding_amount' => 0,
                'total_amount' => $due['balance'],
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->toDateString(),
            ]);

            $invoice->lines()->create([
                'description' => 'Balance of order '.$order->number.' after amendment · refer to Cash Bill '.$first->number
                    .' · order total RM '.number_format($due['total'], 2).' less RM '.number_format($due['billed'], 2).' billed',
                'amount' => $due['balance'],
            ]);

            QuotationStatusLog::query()->create([
                'quotation_id' => $order->id,
                'from_status' => $order->status->value,
                'to_status' => $order->status->value,
                'user_id' => $actor->id,
                'remarks' => 'Cash Bill '.$invoice->number.' issued for the balance RM '.number_format($due['balance'], 2).' (refer to '.$first->number.')',
            ]);

            return $invoice;
        });
    }
}
