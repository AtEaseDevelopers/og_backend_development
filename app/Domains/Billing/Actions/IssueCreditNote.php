<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Integration\Models\SyncLog;
use App\Domains\Integration\Services\MyInvoisClient;
use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Models\User;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A Credit Note from a Goods Return Slip, against the CSN's invoice (client, 6 Dec 2026: goods returned and the
 * payment refunded in part or in full, so the invoice amount changes):
 *  - the amount is worked out from the items returned (before tax) and may be changed; SST follows the CSN's;
 *  - the invoice keeps its figure, its balance and the statement go down by the note;
 *  - the invoice had a valid e-invoice: the note goes to LHDN as a credit note e-invoice that refers to it;
 *  - money paid back to the customer becomes a Refund Note (Billing -> Refund Notes), completed there as usual.
 * The drivers' commission is not touched.
 */
class IssueCreditNote
{
    public function __construct(private DocumentNumberingService $numbering, private MyInvoisClient $myInvois) {}

    /** @param  array{amount?: mixed, refund_amount?: mixed, reason?: ?string}  $data  amount: before tax */
    public function execute(GoodsReturnSlip $slip, array $data, User $actor): CreditNote
    {
        $slip->loadMissing('consignmentNote', 'creditNote');
        $csn = $slip->consignmentNote;

        if ($slip->creditNote) {
            throw new InvalidArgumentException('Credit Note '.$slip->creditNote->number.' was already issued for this slip.');
        }

        $invoice = $csn ? static::invoiceOf($csn) : null;

        if (! $invoice) {
            throw new InvalidArgumentException('This CSN is not on an invoice yet. A Credit Note is issued against an invoice.');
        }

        $suggested = static::suggest($slip);
        $subtotal = is_numeric($data['amount'] ?? null) ? round((float) $data['amount'], 2) : $suggested['subtotal'];

        if ($subtotal <= 0) {
            throw new InvalidArgumentException('Enter the amount to credit.');
        }

        $tax = round($subtotal * static::taxShare($csn), 2);
        $total = round($subtotal + $tax, 2);

        // never more than the CSN was charged, nor more than what is left of the invoice after earlier notes
        $csnLeft = round((float) $csn->total_amount - (float) CreditNote::query()->where('consignment_note_id', $csn->id)->sum('total_amount'), 2);
        if ($total > $csnLeft + 0.005) {
            throw new InvalidArgumentException('The credit (RM '.number_format($total, 2).') is more than what is left of this CSN (RM '.number_format(max(0, $csnLeft), 2).').');
        }

        $invoiceLeft = static::creditable($invoice);
        if ($total > $invoiceLeft + 0.005) {
            throw new InvalidArgumentException('The credit (RM '.number_format($total, 2).') is more than what is left of invoice '.$invoice->number.' (RM '.number_format(max(0, $invoiceLeft), 2).').');
        }

        $refund = round(max(0, (float) ($data['refund_amount'] ?? 0)), 2);
        if ($refund > $total + 0.005) {
            throw new InvalidArgumentException('The money paid back cannot be more than the Credit Note (RM '.number_format($total, 2).').');
        }

        return DB::transaction(function () use ($slip, $csn, $invoice, $data, $actor, $subtotal, $tax, $total, $refund) {
            $note = CreditNote::query()->create([
                'number' => $this->numbering->next((int) $invoice->source_branch_id, DocumentType::CreditNote),
                'company_id' => $invoice->company_id,
                'source_branch_id' => $invoice->source_branch_id,
                'customer_id' => $invoice->customer_id,
                'invoice_id' => $invoice->id,
                'consignment_note_id' => $csn->id,
                'goods_return_slip_id' => $slip->id,
                'credit_date' => now()->toDateString(),
                'reason' => filled($data['reason'] ?? null) ? $data['reason'] : 'Goods returned ('.$slip->number.'): '.$slip->reasonLabel(),
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'total_amount' => $total,
                'refund_amount' => $refund,
                'created_by' => $actor->id,
            ]);

            if ($refund > 0) {
                $refundNote = RefundNote::query()->create([
                    'number' => $this->numbering->next((int) $invoice->source_branch_id, DocumentType::RefundNote),
                    'company_id' => $invoice->company_id,
                    'source_branch_id' => $invoice->source_branch_id,
                    'customer_id' => $invoice->customer_id,
                    'quotation_id' => $csn->quotation_id,
                    'invoice_id' => $invoice->id,
                    'amount' => $refund,
                    'knock_off_invoice_number' => $invoice->number,
                    'remarks' => 'Credit Note '.$note->number.' · Goods Return Slip '.$slip->number,
                    'status' => RefundNote::STATUS_DRAFT,
                    'created_by' => $actor->id,
                ]);
                $note->update(['refund_note_id' => $refundNote->id]);
            }

            $this->submitEinvoice($note, $invoice, $actor);
            static::refreshInvoice($invoice);

            activity()->performedOn($csn)->causedBy($actor)->log('Credit Note '.$note->number.' issued against '.$invoice->number.': RM '.number_format($total, 2));

            return $note->fresh();
        });
    }

    /**
     * The Credit Note of a voided CSN (user, 10 Dec 2026: made by itself when the CSN is voided): what is left of the
     * CSN's amount, against the invoice / cash bill that bills it, so the invoice's balance, the statement and the
     * customer's credit used go down. Null when the CSN is on no invoice (nothing was billed) or nothing is left.
     */
    public function forVoidedCsn(ConsignmentNote $csn, User $actor, string $reason, float $fee = 0): ?CreditNote
    {
        $invoice = static::invoiceOf($csn);

        if (! $invoice || $invoice->status === InvoiceStatus::Draft->value) {
            return null;
        }

        $total = round(min(
            (float) $csn->total_amount - (float) CreditNote::query()->where('consignment_note_id', $csn->id)->sum('total_amount'),
            static::creditable($invoice),
        ), 2);
        // a cancellation fee stays charged on the bill (client, 16 Dec 2026): the note is for the rest, and says so
        $fee = round(max(0, min($fee, $total)), 2);
        $total = round($total - $fee, 2);

        if ($total <= 0) {
            return null;
        }

        $share = static::taxShare($csn);
        $subtotal = round($total / (1 + $share), 2);

        $note = CreditNote::query()->create([
            'number' => $this->numbering->next((int) $invoice->source_branch_id, DocumentType::CreditNote),
            'company_id' => $invoice->company_id,
            'source_branch_id' => $invoice->source_branch_id,
            'customer_id' => $invoice->customer_id,
            'invoice_id' => $invoice->id,
            'consignment_note_id' => $csn->id,
            'credit_date' => now()->toDateString(),
            'reason' => 'CSN '.$csn->number.' voided: '.$reason.($fee > 0 ? ' · Cancellation fee RM '.number_format($fee, 2).' charged' : ''),
            'subtotal' => $subtotal,
            'tax_amount' => round($total - $subtotal, 2),
            'total_amount' => $total,
            'refund_amount' => 0,
            'created_by' => $actor->id,
        ]);

        // LHDN not reached: the void still goes through; the note is sent again from Billing -> Credit Notes
        try {
            $this->submitEinvoice($note, $invoice, $actor);
        } catch (\Throwable $e) {
            report($e);
        }

        static::refreshInvoice($invoice);
        activity()->performedOn($csn)->causedBy($actor)->log('Credit Note '.$note->number.' issued against '.$invoice->number.' (CSN voided): RM '.number_format($total, 2));

        return $note->fresh();
    }

    /**
     * An order billed for more than it is now worth (user, 10 Dec 2026: billed RM 100, the customer changed an item,
     * now RM 80 - a Credit Note for the RM 20): Credit Notes for the difference against the bills issued for the
     * order (its Cash Bill / invoice, the newest first), made by itself when the order is amended. Nothing when the
     * order has no bill of its own, or is not billed for more than its total.
     *
     * @return list<CreditNote>
     */
    public function forAmendedOrder(\App\Domains\Quotation\Models\Quotation $order, User $actor, ?float $oldTotal = null, bool $lockedOnly = false, ?float $excessOverride = null): array
    {
        // the order's bills: its own, or linked to it (a bill may carry several orders)
        $bills = Invoice::query()->withoutGlobalScopes()
            ->where(fn ($q) => $q->where('quotation_id', $order->id)->orWhereHas('quotations', fn ($w) => $w->where('quotations.id', $order->id)))
            ->whereIn('type', ['cash_bill', 'cod'])
            ->whereNotIn('status', [InvoiceStatus::Cancelled->value, InvoiceStatus::Draft->value])
            ->with('quotations')
            ->orderByDesc('id')
            ->get();

        // only the bills older than 3 days: a newer one is changed itself (App\Support\BillWindow)
        if ($lockedOnly) {
            $bills = $bills->filter(fn (Invoice $bill) => \App\Support\BillWindow::locked($bill))->values();
        }

        if ($bills->isEmpty()) {
            return [];
        }

        // what those bills should come to: this order's total and the totals of the other live orders on them
        $others = $bills->flatMap->quotations->unique('id')
            ->reject(fn ($other) => (int) $other->id === (int) $order->id || in_array($other->status, [\App\Enums\QuotationStatus::Cancelled, \App\Enums\QuotationStatus::Superseded], true));
        $worth = (float) $order->total_amount + (float) $others->sum('total_amount');
        $excess = $excessOverride ?? round($bills->sum(fn (Invoice $bill) => static::creditable($bill)) - $worth, 2);
        $csn = $order->consignmentNotes()->where('status', '!=', \App\Enums\CsnStatus::Cancelled->value)->orderBy('id')->first();
        $notes = [];

        foreach ($bills as $bill) {
            $part = round(min($excess, static::creditable($bill)), 2);

            if ($part < 0.01) {
                continue;
            }

            $tax = (float) $bill->total_amount > 0 ? round($part * (float) $bill->tax_amount / (float) $bill->total_amount, 2) : 0.0;

            $note = CreditNote::query()->create([
                'number' => $this->numbering->next((int) $bill->source_branch_id, DocumentType::CreditNote),
                'company_id' => $bill->company_id,
                'source_branch_id' => $bill->source_branch_id,
                'customer_id' => $bill->customer_id,
                'invoice_id' => $bill->id,
                'consignment_note_id' => $csn?->id,
                'credit_date' => now()->toDateString(),
                'reason' => 'Order '.$order->orderNumber().' amended: total '.($oldTotal !== null ? 'RM '.number_format($oldTotal, 2).' → ' : '').'RM '.number_format((float) $order->total_amount, 2),
                'subtotal' => round($part - $tax, 2),
                'tax_amount' => $tax,
                'total_amount' => $part,
                'refund_amount' => 0,
                'created_by' => $actor->id,
            ]);

            try {
                $this->submitEinvoice($note, $bill, $actor);
            } catch (\Throwable $e) {
                report($e);
            }

            static::refreshInvoice($bill);
            activity()->performedOn($order)->causedBy($actor)->log('Credit Note '.$note->number.' issued against '.$bill->number.' (order amended): RM '.number_format($part, 2));

            $notes[] = $note->fresh();
            $excess = round($excess - $part, 2);
        }

        return $notes;
    }

    /** A credit note e-invoice to LHDN, only when the invoice itself had a valid one (it refers to the invoice's UUID). */
    public function submitEinvoice(CreditNote $note, Invoice $invoice, ?User $actor = null): CreditNote
    {
        $original = $invoice->einvoiceSubmission;

        if (! $original || $original->status !== 'valid' || blank($original->uuid)) {
            return $note;
        }

        $result = $this->myInvois->submit([
            'document_type' => 'credit_note',
            'credit_note_number' => $note->number,
            'original_invoice_number' => $invoice->number,
            'original_uuid' => $original->uuid,
            'branch' => $invoice->sourceBranch?->code,
            'total' => (float) $note->total_amount,
            'tax' => (float) $note->tax_amount,
            'reason' => $note->reason,
            'buyer' => $original->buyer_info,
        ]);

        $note->update([
            'einvoice_status' => $result['ok'] ? 'valid' : 'failed',
            'einvoice_uuid' => $result['uuid'],
            'einvoice_submitted_at' => $result['ok'] ? now() : null,
            'einvoice_response' => $result['raw'] ?: ['message' => $result['message']],
        ]);

        SyncLog::query()->create([
            'company_id' => $note->company_id,
            'source_branch_id' => $note->source_branch_id,
            'integration' => 'myinvois',
            'document_type' => 'credit_note',
            'document_id' => $note->id,
            'external_ref' => $result['uuid'],
            'status' => $result['ok'] ? 'synced' : 'failed',
            'retry_count' => 1,
            'error_message' => $result['ok'] ? null : $result['message'],
            'payload' => $result['raw'],
            'synced_by' => $actor?->id,
            'synced_at' => $result['ok'] ? now() : null,
        ]);

        return $note->fresh();
    }

    /** The invoice (or cash bill) that bills the CSN: its own, else the one whose lines carry it (a monthly invoice). */
    public static function invoiceOf(ConsignmentNote $csn): ?Invoice
    {
        return Invoice::query()
            ->whereNot('status', InvoiceStatus::Cancelled->value)
            ->where(fn ($q) => $q
                ->where('consignment_note_id', $csn->id)
                ->orWhereHas('lines', fn ($line) => $line->where('consignment_note_id', $csn->id))
                ->when(filled($csn->invoice_number), fn ($w) => $w->orWhere(fn ($n) => $n->where('number', $csn->invoice_number)->where('company_id', $csn->company_id))))
            ->latest('id')
            ->first();
    }

    /**
     * The amount the slip's items come to: before tax, the tax, and the total.
     *
     * @return array{subtotal: float, tax: float, total: float}
     */
    public static function suggest(GoodsReturnSlip $slip): array
    {
        $slip->loadMissing('consignmentNote');
        $subtotal = $slip->itemsAmount();
        $tax = $slip->consignmentNote ? round($subtotal * static::taxShare($slip->consignmentNote), 2) : 0.0;

        return ['subtotal' => $subtotal, 'tax' => $tax, 'total' => round($subtotal + $tax, 2)];
    }

    /** What is left of an invoice to credit: its total less the Credit Notes already issued against it. */
    public static function creditable(Invoice $invoice): float
    {
        return round((float) $invoice->total_amount - $invoice->creditedAmount(), 2);
    }

    /** Paid, part paid or outstanding, counting the Credit Notes as settled (RecordPayment uses the same rule). */
    public static function refreshInvoice(Invoice $invoice): void
    {
        if (in_array($invoice->status, [InvoiceStatus::Cancelled->value, InvoiceStatus::Draft->value], true)) {
            return;
        }

        $paid = (float) Payment::query()->where('invoice_id', $invoice->id)->where('status', 'completed')->sum('amount');
        $settled = $paid + $invoice->creditedAmount();

        $invoice->update(['status' => match (true) {
            $settled + 0.0001 >= (float) $invoice->total_amount => InvoiceStatus::Paid->value,
            $settled > 0 => InvoiceStatus::PartiallyPaid->value,
            default => InvoiceStatus::Outstanding->value,
        }]);
    }

    /** The CSN's tax as a share of its amount before tax (0 when it carries no SST). */
    private static function taxShare(ConsignmentNote $csn): float
    {
        $before = $csn->amountBeforeTax();

        return $before > 0 && (float) $csn->tax_amount > 0 ? (float) $csn->tax_amount / $before : 0.0;
    }
}
