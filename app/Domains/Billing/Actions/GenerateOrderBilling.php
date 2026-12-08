<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Notification\Actions\SendNotification;
use App\Domains\Quotation\Actions\ConvertQuotationToCsns;
use App\Domains\Quotation\Models\Quotation;
use App\Domains\Quotation\Models\QuotationStatusLog;
use App\Enums\BillingStatus;
use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\OrderType;
use App\Enums\QuotationStatus;
use App\Models\User;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Section G + H: after payment completes or Admin releases the order, issue the billing documents and then
 * — only on success — create the CSN(s) with status "Pending Lorry Assignment". Failure keeps the order in
 * "Billing Generation Failed" and never creates a CSN; retry never duplicates an existing document.
 *
 * - Cash: one Cash Bill per completed payment transaction, before the CSN.
 * - COD: no invoice up front; the COD invoice is issued once the order is fully paid (issueInvoice, called
 *   from RefreshOrderPaidAmount after every payment change).
 * - Term (credit): no invoice up front; Admin generates the invoice whenever they want after the CSN
 *   (e.g. once the CSN is returned) with issueInvoice.
 *
 * One invoice per order (client, 11 Nov 2026: 1 Order → 2 CSNs → 1 Invoice): the records of one order (its
 * consignor–consignee pairs, each with its own CSN) with the same payment term share their billing document —
 * - Cash: the payments of the order's records taken together (same method and reference, the same day) are one
 *   Cash Bill; a payment made at another time is its own Cash Bill.
 * - COD: one COD invoice once every COD record of the order with a CSN is fully paid.
 * - Term: Admin's invoice covers every Term record of the order that has its CSN and no invoice yet.
 */
class GenerateOrderBilling
{
    public function __construct(
        private DocumentNumberingService $numbering,
        private ConvertQuotationToCsns $convert,
        private SendNotification $notify,
    ) {}

    /**
     * The billed order's CSN(s), with its billing documents and payments linked to the (first) CSN for the CSN views.
     *
     * @param  Collection<int, Invoice>|null  $invoices  the billing issued now (null: the order's invoices)
     */
    public function createCsns(Quotation $quotation, ?User $actor = null, ?Collection $invoices = null): Collection
    {
        $actor ??= User::query()->role('super_admin')->first();
        $quotation->loadMissing(['invoices', 'proformaInvoice']);
        $invoices ??= $quotation->invoices;

        $csns = $quotation->consignmentNotes()->exists()
            ? $quotation->consignmentNotes()->get()
            : $this->convert->execute(
                $quotation->fresh(['customer', 'branch', 'lines', 'destinations', 'invoices', 'proformaInvoice']),
                $actor,
                $quotation->orderType()?->billingType()->value ?? 'cash_bill',
            );

        // Link the billing documents to the (first) CSN for the legacy CSN views
        $firstCsn = $csns->first();

        if ($firstCsn) {
            foreach ($invoices as $invoice) {
                // an order's invoice bills several records: each line takes the CSN of its own record
                $ownLines = $invoice->lines()->whereNull('consignment_note_id')
                    ->where(fn ($q) => $q->whereNull('quotation_id')->orWhere('quotation_id', $quotation->id));

                if (! $invoice->consignment_note_id) {
                    $invoice->update(['consignment_note_id' => $firstCsn->id]);
                    $ownLines->update(['consignment_note_id' => $firstCsn->id]);
                } elseif ($invoice->lines()->where('quotation_id', $quotation->id)->exists()) {
                    $ownLines->where('quotation_id', $quotation->id)->update(['consignment_note_id' => $firstCsn->id]);
                }
            }

            if ($quotation->proformaInvoice && ! $quotation->proformaInvoice->consignment_note_id) {
                $quotation->proformaInvoice->update(['consignment_note_id' => $firstCsn->id]);
            }

            Payment::query()->where('quotation_id', $quotation->id)->whereNull('consignment_note_id')
                ->update(['consignment_note_id' => $firstCsn->id]);
        }

        return $csns;
    }

    /** @return array{ok: bool, error: ?string, invoices: Collection<int, Invoice>, csns: Collection} */
    public function execute(Quotation $quotation, ?User $actor = null): array
    {
        $quotation->loadMissing(['customer', 'branch', 'lines', 'destinations', 'invoices', 'proformaInvoice']);
        $actor ??= User::query()->role('super_admin')->first();

        if ($quotation->status === QuotationStatus::Converted && $quotation->billingStatus() === BillingStatus::Generated) {
            return ['ok' => true, 'error' => null, 'invoices' => $quotation->invoices, 'csns' => $quotation->consignmentNotes()->get()];
        }

        if (! $quotation->isEligibleForBilling()) {
            throw new InvalidArgumentException($quotation->billingBlockReason() ?? 'Order is not eligible for billing.');
        }

        try {
            $result = DB::transaction(function () use ($quotation, $actor) {
                $invoices = match ($quotation->orderType()) {
                    OrderType::Cash => $this->cashBills($quotation),
                    // a COD order already paid in full gets its invoice now; otherwise once fully paid
                    OrderType::Cod => $this->isFullyPaid($quotation) ? $this->invoice($quotation) : collect(),
                    OrderType::Term => collect(),
                    default => $this->invoice($quotation),
                };

                $quotation->update([
                    'billing_status' => BillingStatus::Generated,
                    'billing_error' => null,
                    'billed_at' => now(),
                ]);

                QuotationStatusLog::query()->create([
                    'quotation_id' => $quotation->id,
                    'from_status' => $quotation->status->value,
                    'to_status' => $quotation->status->value,
                    'user_id' => $actor?->id,
                    'remarks' => $invoices->isNotEmpty()
                        ? 'Billing issued: '.$invoices->pluck('number')->implode(', ')
                        : ($quotation->orderType() === OrderType::Term
                            ? 'Released for CSN · the invoice is generated by Admin later'
                            : 'Released for CSN · the COD invoice is issued once the order is fully paid'),
                ]);

                // Only after billing succeeded: create the CSN(s); a Store order's CSN waits for its goods at the
                // store ("Ready for CSN", MarkStoreItemReady)
                $csns = $quotation->awaitsItem() ? collect() : $this->createCsns($quotation, $actor, $invoices);

                return ['invoices' => $invoices, 'csns' => $csns];
            });
        } catch (Throwable $e) {
            $quotation->update([
                'billing_status' => BillingStatus::Failed,
                'billing_error' => mb_substr($e->getMessage(), 0, 1000),
            ]);

            QuotationStatusLog::query()->create([
                'quotation_id' => $quotation->id,
                'from_status' => $quotation->status->value,
                'to_status' => $quotation->status->value,
                'user_id' => $actor?->id,
                'remarks' => 'Billing generation failed: '.mb_substr($e->getMessage(), 0, 500),
            ]);

            report($e);

            return ['ok' => false, 'error' => $e->getMessage(), 'invoices' => collect(), 'csns' => collect()];
        }

        $this->notifyCustomer($quotation->fresh(['customer']), $result['invoices'], $result['csns']);

        return ['ok' => true, 'error' => null, 'invoices' => $result['invoices'], 'csns' => $result['csns']];
    }

    /**
     * Cash orders: one Cash Bill per completed cash payment transaction (3 payments = 3 Cash Bills).
     * An admin release without a payment issues a single outstanding Cash Bill for the total.
     *
     * @return Collection<int, Invoice>
     */
    private function cashBills(Quotation $quotation): Collection
    {
        $payments = Payment::query()
            ->where('quotation_id', $quotation->id)
            ->where('status', 'completed')
            ->orderBy('id')
            ->get();

        $bills = collect();

        foreach ($payments as $payment) {
            // its own Cash Bill, or the order's Cash Bill this payment was added to
            $existing = Invoice::query()->where('payment_id', $payment->id)->first()
                ?? ($payment->invoice_id ? Invoice::query()->whereKey($payment->invoice_id)->where('type', 'cash_bill')->first() : null);

            if ($existing) {
                $bills->push($existing);

                continue;
            }

            // one Cash Bill for the order: this payment joins the Cash Bill of the same payment on another record
            if ($shared = $this->orderCashBill($quotation, $payment)) {
                $bills->push($this->addToInvoice($shared, $quotation, (float) $payment->amount, [
                    ['description' => sprintf('Cash Bill — %s payment%s for order %s', ucfirst(str_replace('_', ' ', (string) $payment->method)), $payment->reference ? ' ref '.$payment->reference : '', $quotation->number), 'amount' => (float) $payment->amount],
                ], $payment));

                continue;
            }

            $bills->push($this->createInvoice($quotation, 'cash_bill', (float) $payment->amount, InvoiceStatus::Paid, [
                ['description' => sprintf('Cash Bill — %s payment%s for order %s', ucfirst(str_replace('_', ' ', (string) $payment->method)), $payment->reference ? ' ref '.$payment->reference : '', $quotation->number), 'amount' => (float) $payment->amount],
            ], $payment));
        }

        if ($bills->isEmpty()) {
            $existing = $quotation->invoices->firstWhere('type', 'cash_bill');

            if ($existing) {
                return collect([$existing]);
            }

            if (! $quotation->isReleased()) {
                throw new InvalidArgumentException('No approved payment found for this cash order.');
            }

            // released without a payment: the order's outstanding Cash Bill of today takes this record too
            $bills->push(($shared = $this->orderCashBill($quotation, null))
                ? $this->addToInvoice($shared, $quotation, (float) $quotation->total_amount, $this->linesFromQuotation($quotation))
                : $this->createInvoice($quotation, 'cash_bill', (float) $quotation->total_amount, InvoiceStatus::Outstanding, $this->linesFromQuotation($quotation)));
        }

        return $bills;
    }

    /**
     * The COD / Term invoice of an order whose CSN already exists: a Term invoice on Admin's request, a COD
     * invoice once fully paid. Never duplicates an existing invoice of the order.
     */
    public function issueInvoice(Quotation $quotation, ?User $actor = null): Invoice
    {
        $quotation = $quotation->fresh(['customer', 'branch', 'lines', 'destinations', 'invoices', 'proformaInvoice']);
        $type = $quotation->orderType();

        if (! in_array($type, [OrderType::Cod, OrderType::Term], true)) {
            throw new InvalidArgumentException('Only COD and credit term orders get an invoice this way.');
        }

        $existing = $quotation->invoices->first(fn (Invoice $i) => $i->type === ($type === OrderType::Cod ? 'cod' : 'term') && $i->status !== 'cancelled');

        if ($existing) {
            return $existing;
        }

        $csn = $quotation->consignmentNotes()->where('status', '!=', 'cancelled')->orderBy('id')->first();

        if (! $csn) {
            throw new InvalidArgumentException('Create the CSN before issuing the invoice.');
        }

        $csnIds = $quotation->consignmentNotes()->where('status', '!=', 'cancelled')->pluck('id');
        $alreadyInvoiced = Invoice::query()->where('status', '!=', 'cancelled')
            ->whereHas('lines', fn ($q) => $q->whereIn('consignment_note_id', $csnIds))
            ->first();

        if ($alreadyInvoiced) {
            throw new InvalidArgumentException('The CSN of this order is already invoiced on '.$alreadyInvoiced->number.'.');
        }

        if ($type === OrderType::Cod && ! $this->isFullyPaid($quotation)) {
            throw new InvalidArgumentException('A COD invoice is issued once the order is fully paid.');
        }

        // one invoice for the order: the other records of the order with the same payment term that have their
        // CSN and no invoice yet are billed on it too
        $others = $this->billableSiblings($quotation);

        if ($type === OrderType::Cod && $others->contains(fn (Quotation $other) => ! $this->isFullyPaid($other))) {
            throw new InvalidArgumentException('The COD invoice of order '.$quotation->orderNumber().' is issued once every consignment note of the order is fully paid.');
        }

        return DB::transaction(function () use ($quotation, $csn, $actor, $others) {
            $invoice = $this->invoice($quotation)->first();
            $invoice->update(['consignment_note_id' => $csn->id]);
            $invoice->lines()->whereNull('consignment_note_id')->update(['consignment_note_id' => $csn->id]);
            Payment::query()->where('quotation_id', $quotation->id)->whereNull('invoice_id')->update(['invoice_id' => $invoice->id]);

            foreach ($others as $other) {
                $otherCsn = $other->consignmentNotes()->where('status', '!=', 'cancelled')->orderBy('id')->first();
                $this->addToInvoice($invoice, $other, (float) $other->total_amount, $this->linesFromQuotation($other));
                $invoice->lines()->where('quotation_id', $other->id)->whereNull('consignment_note_id')->update(['consignment_note_id' => $otherCsn?->id]);
                Payment::query()->where('quotation_id', $other->id)->whereNull('invoice_id')->update(['invoice_id' => $invoice->id]);
            }

            $invoice = $this->syncStatus($invoice);

            foreach (collect([$quotation])->merge($others) as $record) {
                QuotationStatusLog::query()->create([
                    'quotation_id' => $record->id,
                    'from_status' => $record->status->value,
                    'to_status' => $record->status->value,
                    'user_id' => $actor?->id,
                    'remarks' => 'Invoice issued: '.$invoice->number.' · RM '.number_format((float) $invoice->total_amount, 2)
                        .($others->isNotEmpty() ? ' · one invoice for order '.$quotation->orderNumber().' ('.collect([$quotation])->merge($others)->pluck('number')->implode(', ').')' : ''),
                ]);
            }

            return $invoice->fresh('lines');
        });
    }

    /**
     * The other live records of the same order with the same payment term and customer (client, 11 Nov 2026: the
     * records of one order share their invoice).
     *
     * @return Collection<int, Quotation>
     */
    public function siblings(Quotation $quotation): Collection
    {
        if (! $quotation->portal_enquiry_id) {
            return collect();
        }

        return Quotation::query()
            ->where('portal_enquiry_id', $quotation->portal_enquiry_id)
            ->whereKeyNot($quotation->id)
            ->where('customer_id', $quotation->customer_id)
            ->whereNotIn('status', [QuotationStatus::Superseded->value, QuotationStatus::Cancelled->value])
            ->whereDoesntHave('newerVersion')
            ->orderBy('id')
            ->get()
            ->filter(fn (Quotation $other) => $other->orderType() === $quotation->orderType())
            ->values();
    }

    /**
     * The siblings a COD / Term invoice issued now also bills: those with a live CSN, no invoice of the kind yet and
     * no CSN invoiced elsewhere (e.g. on a monthly invoice).
     *
     * @return Collection<int, Quotation>
     */
    private function billableSiblings(Quotation $quotation): Collection
    {
        $kind = $quotation->orderType() === OrderType::Cod ? 'cod' : 'term';

        return $this->siblings($quotation)->filter(function (Quotation $other) use ($kind): bool {
            $csnIds = $other->consignmentNotes()->where('status', '!=', 'cancelled')->pluck('id');

            return $csnIds->isNotEmpty()
                && ! $other->invoices()->where('type', $kind)->where('status', '!=', 'cancelled')->exists()
                && ! Invoice::query()->where('status', '!=', 'cancelled')->whereHas('lines', fn ($q) => $q->whereIn('consignment_note_id', $csnIds))->exists();
        })->values();
    }

    /**
     * A COD order gets its one invoice once every COD record of the order that has its CSN is fully paid (and its
     * driver collections are verified); false while another record of the order is still to be paid.
     */
    public function codOrderFullyPaid(Quotation $quotation): bool
    {
        return ! $this->billableSiblings($quotation)->contains(fn (Quotation $other) => ! $this->isFullyPaid($other)
            || Payment::query()->where('quotation_id', $other->id)->where('status', 'completed')->where('method', 'cod')
                ->where(fn ($q) => $q->whereNull('reconciliation_status')->orWhere('reconciliation_status', 'pending'))->exists());
    }

    /**
     * The order's Cash Bill a record joins instead of getting its own: issued today for another record of the order,
     * for the same payment (method and reference) — or, without a payment, its outstanding Cash Bill of a release.
     */
    private function orderCashBill(Quotation $quotation, ?Payment $payment): ?Invoice
    {
        $siblingIds = $this->siblings($quotation)->pluck('id');

        if ($siblingIds->isEmpty()) {
            return null;
        }

        return Invoice::query()
            ->where('type', 'cash_bill')
            ->where('status', '!=', 'cancelled')
            ->whereDate('invoice_date', now()->toDateString())
            ->whereHas('quotations', fn ($q) => $q->whereIn('quotations.id', $siblingIds))
            ->when(
                $payment,
                fn ($query) => $query->whereHas('payment', fn ($q) => $q->where('method', $payment->method)
                    ->where(fn ($r) => filled($payment->reference) ? $r->where('reference', $payment->reference) : $r->whereNull('reference')->orWhere('reference', ''))),
                fn ($query) => $query->whereNull('payment_id'),
            )
            ->orderBy('id')
            ->first();
    }

    /**
     * Bill another record of the order on an invoice: its lines, its amount on the totals, the record on the invoice.
     *
     * @param  list<array{description: string, amount: float}>  $lines
     */
    private function addToInvoice(Invoice $invoice, Quotation $record, float $amount, array $lines, ?Payment $payment = null): Invoice
    {
        foreach ($lines as $line) {
            $invoice->lines()->create(['quotation_id' => $record->id, 'description' => $line['description'], 'amount' => $line['amount']]);
        }

        $tax = round((float) $invoice->tax_amount + $this->taxShare($record, $amount), 2);
        $total = round((float) $invoice->total_amount + $amount, 2);
        // the rounding of a Cash / COD amount is its own figure, not part of the charges (client, 9 Dec 2026)
        $rounding = round((float) $invoice->rounding_amount + $this->roundingShare($record, $amount), 2);
        // lines that carry the payment (the amount paid) are not the charges: those are what is left of the total
        $carriesPayment = abs((float) collect($lines)->sum('amount') - $amount) < 0.005;
        $subtotal = $carriesPayment
            ? round($total - $tax - $rounding, 2)
            : min(round((float) $invoice->subtotal + collect($lines)->sum('amount'), 2), round($total - $tax - $rounding, 2));

        $invoice->update([
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'rounding_amount' => round($total - $subtotal - $tax, 2),
            'total_amount' => $total,
        ]);
        $invoice->quotations()->syncWithoutDetaching([$record->id]);

        if ($payment && ! $payment->invoice_id) {
            $payment->update(['invoice_id' => $invoice->id]);
        }

        $record->unsetRelation('invoices');

        return $this->syncStatus($invoice)->load('lines');
    }

    /** An order invoice's status from what its records have paid: paid, partially paid or outstanding. */
    private function syncStatus(Invoice $invoice): Invoice
    {
        $paid = $invoice->isCashBill()
            ? (float) Payment::query()->where('invoice_id', $invoice->id)->where('status', 'completed')->sum('amount')
            : (float) $invoice->quotations()->get()->sum(fn (Quotation $record) => RefreshOrderPaidAmount::livePaid($record));

        $invoice->update(['status' => match (true) {
            $paid + 0.005 >= (float) $invoice->total_amount => InvoiceStatus::Paid->value,
            $paid > 0 => InvoiceStatus::PartiallyPaid->value,
            default => InvoiceStatus::Outstanding->value,
        }]);

        return $invoice;
    }

    private function isFullyPaid(Quotation $quotation): bool
    {
        return RefreshOrderPaidAmount::livePaid($quotation) + 0.005 >= (float) $quotation->total_amount;
    }

    /** @return Collection<int, Invoice> */
    private function invoice(Quotation $quotation): Collection
    {
        $type = $quotation->orderType() === OrderType::Cod ? 'cod' : 'term';
        $existing = $quotation->invoices->firstWhere('type', $type);

        if ($existing) {
            return collect([$existing]);
        }

        // a record billed before its CSN (a COD order paid in full up front): the order's invoice issued today for
        // another record of the order takes this record too
        $siblingIds = $quotation->consignmentNotes()->exists() ? collect() : $this->siblings($quotation)->pluck('id');
        $shared = $siblingIds->isEmpty() ? null : Invoice::query()
            ->where('type', $type)
            ->where('status', '!=', 'cancelled')
            ->whereDate('invoice_date', now()->toDateString())
            ->whereHas('quotations', fn ($q) => $q->whereIn('quotations.id', $siblingIds))
            ->orderBy('id')
            ->first();

        if ($shared) {
            return collect([$this->addToInvoice($shared, $quotation, (float) $quotation->total_amount, $this->linesFromQuotation($quotation))]);
        }

        $paid = RefreshOrderPaidAmount::livePaid($quotation);
        $status = $paid + 0.005 >= (float) $quotation->total_amount
            ? InvoiceStatus::Paid
            : ($paid > 0 ? InvoiceStatus::PartiallyPaid : InvoiceStatus::Outstanding);

        return collect([$this->createInvoice($quotation, $type, (float) $quotation->total_amount, $status, $this->linesFromQuotation($quotation))]);
    }

    /** The service tax inside an amount billed for a record: all of the record's tax, or its share of a part payment. */
    private function taxShare(Quotation $record, float $amount): float
    {
        return \App\Support\InvoiceDocumentData::taxShare((float) $record->tax_amount, (float) $record->total_amount, $amount);
    }

    /** The rounding inside an amount billed for a record: all of the record's rounding, or none on a part payment. */
    private function roundingShare(Quotation $record, float $amount): float
    {
        return abs($amount - (float) $record->total_amount) < 0.005 ? round((float) $record->rounding_amount, 2) : 0.0;
    }

    /** @return list<array{description: string, amount: float}> */
    private function linesFromQuotation(Quotation $quotation): array
    {
        $lines = $quotation->lines
            ->filter(fn ($line) => (float) $line->line_total > 0)
            ->map(fn ($line) => [
                'description' => trim(\App\Support\ItemLabel::of($line).' x '.rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.').' '.($line->uom ?? '')),
                'amount' => (float) $line->line_total,
            ])
            ->values()
            ->all();

        return $lines !== [] ? $lines : [['description' => 'Transport charges — '.$quotation->number, 'amount' => (float) $quotation->total_amount]];
    }

    /** @param  list<array{description: string, amount: float}>  $lines */
    private function createInvoice(Quotation $quotation, string $type, float $total, InvoiceStatus $status, array $lines, ?Payment $payment = null): Invoice
    {
        $rounded = round($total, 2);
        // the service tax is its own figure (client, 1 Dec 2026: a cash bill printed RM 15.90 charges and RM 0.00 tax);
        // the charges are what is left, whether the lines carry the items (before tax) or the payment (with tax)
        $tax = $this->taxShare($quotation, $rounded);
        // the rounding of a Cash / COD amount (client, 9 Dec 2026: 1-7 sen down, 8-9 sen up) is the record's, printed
        // on the Rounding Adj. line; a Term invoice has none
        $charges = round($rounded - $tax - $this->roundingShare($quotation, $rounded), 2);
        // a line that carries the payment (the amount paid, rounded) is not the charges: those are what is left
        $subtotal = abs((float) collect($lines)->sum('amount') - $rounded) < 0.005 ? $charges : min(round(collect($lines)->sum('amount'), 2), $charges);
        $dueDays = $type === 'term' ? (int) ($quotation->customer?->credit_term_days ?? 0) : 0;

        $invoice = Invoice::query()->create([
            // each invoice document has its own running number (user, 11 Nov 2026): a cash bill CBKL…, a COD invoice
            // CIKL…, a credit / term invoice IVKL…
            'number' => $this->numbering->nextAt($quotation->saLocation, $quotation->branch, match ($type) {
                'cash_bill' => DocumentType::CashBill,
                'cod' => DocumentType::CodInvoice,
                default => DocumentType::Invoice,
            }),
            'company_id' => $quotation->company_id,
            'source_branch_id' => $quotation->branch_id,
            'customer_id' => $quotation->customer_id,
            'quotation_id' => $quotation->id,
            'proforma_invoice_id' => $quotation->proformaInvoice?->id,
            'payment_id' => $payment?->id,
            'type' => $type,
            'billing_month' => now()->format('Y-m'),
            'status' => $status->value,
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'rounding_amount' => round($rounded - $subtotal - $tax, 2),
            'total_amount' => $rounded,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays($dueDays)->toDateString(),
        ]);

        foreach ($lines as $line) {
            $invoice->lines()->create(['quotation_id' => $quotation->id, 'description' => $line['description'], 'amount' => $line['amount']]);
        }

        if ($payment && ! $payment->invoice_id) {
            $payment->update(['invoice_id' => $invoice->id]);
        }

        return $invoice->load('lines');
    }

    private function notifyCustomer(Quotation $quotation, Collection $invoices, Collection $csns): void
    {
        $customer = $quotation->customer;
        $isCash = $quotation->orderType() === OrderType::Cash;

        // COD / Term without an invoice yet: the invoice gets its own email when it is issued
        if ($invoices->isEmpty()) {
            return;
        }

        $this->notify->execute(
            event: 'billing_issued',
            recipient: ['type' => 'customer', 'name' => $customer?->company_name, 'email' => $customer?->email, 'phone' => $customer?->phone],
            subject: ($isCash ? 'Cash Bill issued for ' : 'Invoice issued for ').$quotation->number,
            message: sprintf(
                "%s %s has been issued for order %s.\nConsignment note(s): %s\nYour delivery is now pending lorry assignment.",
                $isCash ? 'Cash Bill' : 'Invoice',
                $invoices->pluck('number')->implode(', '),
                $quotation->number,
                $csns->pluck('number')->implode(', ') ?: '—',
            ),
            related: $quotation,
        );
    }
}
