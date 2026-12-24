<?php

namespace App\Domains\Quotation\Actions;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Commission\Actions\AdjustCommissionSlip;
use App\Domains\Commission\Models\CommissionLineItem;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Quotation\Models\PortalEnquiry;
use App\Domains\Quotation\Models\Quotation;
use App\Domains\Quotation\Models\QuotationStatusLog;
use App\Enums\CsnStatus;
use App\Enums\DeliveryOrderStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentSubmissionStatus;
use App\Enums\PortalEnquiryStatus;
use App\Enums\QuotationStatus;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Void an order (user, 10 Dec 2026), at any stage, even delivered. The order stops and everything made from it
 * follows:
 *   - the order: Cancelled, marked voided (who, when, why);
 *   - its CSNs: Cancelled; their lorry jobs (delivery orders): Cancelled;
 *   - the drivers' commission of those CSNs: voided - the line stays on the commission sheet, shown grey; in a batch
 *     not yet confirmed it no longer counts in the totals; a confirmed batch keeps its totals (already settled);
 *   - a CSN that was billed: a Credit Note for it against its Cash Bill / invoice (user, 10 Dec 2026), the bill stays;
 *     the window asks (user, 12 Dec 2026): "Create credit note?" No = no Credit Note now, what was paid is the
 *     customer's extra money for a new order (CustomerCredit) and the Credit Note is made after 3 days or at its
 *     first use; Yes + "Create refund note?" Yes = a draft Refund Note for what was paid;
 *     a bill without a CSN yet is Cancelled when every order on it is cancelled;
 *   - a payment already received stays in Payment Records as received (refunded or credited by hand); a payment
 *     still waiting for approval is cancelled.
 * Nothing is deleted.
 */
class VoidOrder
{
    public function __construct(private AdjustCommissionSlip $slips, private \App\Domains\Billing\Actions\IssueCreditNote $creditNotes) {}

    /**
     * The fields of the Void order window (order page and order list): the reason, and whether the customer is charged
     * for the void (user, 10 Dec 2026) - yes: the amount, billed on an Other Invoice.
     *
     * @return list<\Filament\Forms\Components\Component>
     */
    public static function formSchema(?Quotation $order = null): array
    {
        // the user chooses (client, 16 Dec 2026; before, only a bill older than 3 days could get a Credit Note): Yes =
        // the bill stays and a Credit Note is made; No = the bill itself is voided, or brought down to the
        // cancellation fee. Asked whenever the order has a bill; Yes to start with when a bill is older than 3 days
        $billed = $order ? \App\Support\BillWindow::billsOf($order)->isNotEmpty() : false;
        $locked = $order ? \App\Support\BillWindow::orderLocked($order) : false;

        return [
            // one Reason for the void and for its Goods Return Slip (end user via user, 24 Dec 2026: the reason was typed
            // on top and chosen again under "Create goods return slip?"): the slip's list, typed only for Other
            ...\App\Domains\Billing\Models\GoodsReturnSlip::reasonFields(),
            // compulsory on a Cash / COD order whose Cash Bill is older than 3 days, counted from the day the bill
            // was made (client's list no. 15, via user 19 Dec 2026): Yes and cannot be switched off
            \Filament\Forms\Components\Toggle::make('credit_note')
                ->label('Create credit note?')
                ->default($locked)
                ->disabled($order ? static::creditNoteCompulsory($order) : false)
                ->dehydrated()
                ->visible($billed),
            // its own choice (client, via user 14 Dec 2026): Yes = a draft Refund Note for what was paid; No = what was
            // paid is the customer's extra money for another order
            // not on a credit term order (user, 19 Dec 2026): nothing was paid up front, so the window offers the
            // Goods Return Slip and the cancellation fee only. A COD order is as a term order here (end user via user,
            // 25 Dec 2026): it is not paid up front either
            \Filament\Forms\Components\Toggle::make('refund_note')
                ->label('Create refund note?')
                ->default(false)
                ->visible(! $order || static::paidUpFront($order->orderType())),
            // the goods go back to the customer (user, 19 Dec 2026: the Goods Return Slip is made here): one slip per
            // CSN of the order, for all its goods not returned yet; the CSN shows it ("Returned to customer"). On a
            // Cash / COD order it is also shown on the order's Refund Note and printed on it
            \Filament\Forms\Components\Toggle::make('goods_return')
                ->label('Create goods return slip?')
                ->default(false)
                ->visible($order ? static::returnableCsns($order)->isNotEmpty() : false)
                ->live(),
            \Filament\Forms\Components\TextInput::make('return_collected_by')
                ->label('Collected by')
                ->maxLength(255)
                ->visible(fn (\Filament\Forms\Get $get): bool => (bool) $get('goods_return')),
            \Filament\Forms\Components\Toggle::make('charge')
                ->label('Charge a cancellation fee?')
                ->live(),
            \Filament\Forms\Components\TextInput::make('charge_amount')
                ->label('Cancellation fee (RM)')
                ->numeric()
                ->minValue(0.01)
                ->prefix('RM')
                ->required()
                ->visible(fn (\Filament\Forms\Get $get): bool => (bool) $get('charge')),
        ];
    }

    /**
     * Paid before the goods move: a Cash order. COD and Term are not, so their void asks no "Create refund note?"
     * and a Goods Return Slip made on their CSN asks no void questions (a refund, when one is due, is made on
     * Billing > Refund Notes).
     */
    public static function paidUpFront(?\App\Enums\OrderType $type): bool
    {
        return ! in_array($type, [\App\Enums\OrderType::Term, \App\Enums\OrderType::Cod], true);
    }

    /** The amount to charge from the window's data; null when the customer is not charged. */
    public static function chargeOf(array $data): ?float
    {
        return ($data['charge'] ?? false) ? (float) ($data['charge_amount'] ?? 0) : null;
    }

    /** Create credit note? (No when the window did not ask: no bill older than 3 days.) */
    public static function creditNoteOf(array $data): bool
    {
        return (bool) ($data['credit_note'] ?? false);
    }

    /** The reason of the void in words, from the window's data: the list's wording, or what was typed for Other. */
    public static function reasonOf(array $data): string
    {
        return \App\Domains\Billing\Models\GoodsReturnSlip::reasonText(\App\Domains\Billing\Models\GoodsReturnSlip::reasonOf($data));
    }

    /**
     * Create goods return slip? The reason (the window's one Reason) and who collected, or null when not asked for.
     *
     * @return array{reason: string, collected_by: ?string}|null
     */
    public static function goodsReturnOf(array $data): ?array
    {
        return ($data['goods_return'] ?? false)
            ? ['reason' => \App\Domains\Billing\Models\GoodsReturnSlip::reasonOf($data), 'collected_by' => filled($data['return_collected_by'] ?? null) ? (string) $data['return_collected_by'] : null]
            : null;
    }

    /** A Cash / COD order with a Cash Bill older than 3 days: its void always makes a Credit Note. */
    public static function creditNoteCompulsory(Quotation $order): bool
    {
        return $order->orderType() !== \App\Enums\OrderType::Term && \App\Support\BillWindow::orderLocked($order);
    }

    /** The order's CSNs (not cancelled, not moved in) with goods that can still go on a Goods Return Slip. */
    public static function returnableCsns(Quotation $order): \Illuminate\Support\Collection
    {
        return $order->consignmentNotes()->where('status', '!=', CsnStatus::Cancelled->value)->get()
            ->filter(fn ($csn) => ! $csn->isMovedIn()
                && collect(\App\Domains\Billing\Actions\CreateGoodsReturnSlip::remaining($csn))->contains(fn (array $line) => $line['left'] > 0))
            ->values();
    }

    /** Create refund note? Its own choice. */
    public static function refundNoteOf(array $data): bool
    {
        return (bool) ($data['refund_note'] ?? false);
    }

    /** The notice after a void: what was done, with a button to open the void charge's invoice. */
    public static function notify(string $orderNumber, array $done): void
    {
        $parts = array_filter([
            $done['csns'] ? $done['csns'].' CSN cancelled' : null,
            $done['commission_lines'] ? $done['commission_lines'].' commission line(s) voided' : null,
            $done['invoices'] ? 'Bill '.implode(', ', $done['invoices']).' cancelled' : null,
            ($done['credit_notes'] ?? []) ? 'Credit Note '.implode(', ', $done['credit_notes']) : null,
            ($done['refund_notes'] ?? []) ? 'Refund Note '.implode(', ', $done['refund_notes']).' (draft)' : null,
            ($done['return_slips'] ?? []) ? 'Goods Return Slip '.implode(', ', $done['return_slips']) : null,
            ($done['fee_at_month_end'] ?? 0) > 0 ? 'Cancellation fee RM '.number_format($done['fee_at_month_end'], 2).' goes on the month-end invoice' : null,
            ($done['extra_money'] ?? null) ? 'RM '.number_format($done['extra_money']['amount'], 2).' kept as the customer\'s extra money for a new order' : null,
            ($done['bills_kept'] ?? []) ? 'Bill '.implode(', ', $done['bills_kept']).' stays as it is (no Credit Note)' : null,
            ($done['bills_amended'] ?? []) ? 'Bill '.implode(', ', $done['bills_amended']) : null,
            ($done['fee_on_bill'] ?? 0) > 0 && ! ($done['bills_amended'] ?? []) ? 'Cancellation fee RM '.number_format($done['fee_on_bill'], 2).' stays charged on the bill' : null,
            ($done['charge_invoice'] ?? null) ? 'Void charge: Other Invoice '.$done['charge_invoice']['number'].' · RM '.number_format($done['charge_invoice']['amount'], 2) : null,
            $done['payments_kept'] > 0 && ! ($done['extra_money'] ?? null) ? 'RM '.number_format($done['payments_kept'], 2).' already received stays in Payment Records' : null,
        ]);

        \Filament\Notifications\Notification::make()
            ->title('Order '.$orderNumber.' voided')
            ->body(implode(' · ', $parts) ?: null)
            ->success()
            ->persistent(($done['charge_invoice'] ?? null) !== null)
            ->actions(($done['charge_invoice'] ?? null) ? [
                \Filament\Notifications\Actions\Action::make('openCharge')
                    ->label('Open invoice '.$done['charge_invoice']['number'].' (PDF)')
                    ->button()
                    ->url(route('filament.admin.other-invoices.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'otherInvoice' => $done['charge_invoice']['id']]), shouldOpenInNewTab: true),
            ] : [])
            ->send();
    }

    public static function allowed(?Quotation $order, ?User $actor = null): bool
    {
        return $order !== null
            && $order->voided_at === null
            && ! in_array($order->status, [QuotationStatus::Cancelled, QuotationStatus::Superseded], true)
            && Permissions::allows('orders.void', $actor ?? auth()->user())
            // Settings > Period Lock (client's no. 26, 22 Dec 2026): not an order of a closed month, or with a bill of one
            && \App\Support\PeriodLock::blockedForOrder($order) === null;
    }

    /**
     * @return array{csns: int, jobs: int, commission_lines: int, invoices: list<string>, credit_notes: list<string>, payments_kept: float}
     */
    public function execute(Quotation $order, User $actor, string $reason, ?float $charge = null, bool $creditNote = true, bool $refundNote = false, ?array $goodsReturn = null): array
    {
        if ($locked = \App\Support\PeriodLock::blockedForOrder($order)) {
            throw new InvalidArgumentException($locked);
        }

        $creditNote = $creditNote || static::creditNoteCompulsory($order);

        if ($goodsReturn !== null && blank($goodsReturn['reason'] ?? null)) {
            throw new InvalidArgumentException('Choose the reason of the return.');
        }

        $reason = trim($reason);
        $charge = $charge !== null ? round($charge, 2) : null;

        if ($charge !== null && $charge <= 0) {
            throw new InvalidArgumentException('Enter the amount to charge the customer for the void.');
        }

        if ($charge !== null && ! $order->customer_id) {
            throw new InvalidArgumentException('The order has no customer to charge.');
        }

        if ($reason === '') {
            throw new InvalidArgumentException('Give the reason for voiding the order.');
        }

        if (! static::allowed($order, $actor)) {
            throw new InvalidArgumentException('This order cannot be voided.');
        }

        return DB::transaction(function () use ($order, $actor, $reason, $charge, $creditNote, $refundNote, $goodsReturn): array {
            $now = now();
            $from = $order->status->value;

            // "Create goods return slip?" Yes: a slip per CSN for all its goods not returned yet, before the CSN is
            // cancelled
            $returnSlips = [];

            if ($goodsReturn !== null) {
                foreach (static::returnableCsns($order) as $csn) {
                    $left = collect(\App\Domains\Billing\Actions\CreateGoodsReturnSlip::remaining($csn))->filter(fn (array $line) => $line['left'] > 0);
                    $slip = app(\App\Domains\Billing\Actions\CreateGoodsReturnSlip::class)->execute($csn, [
                        'items' => $left->map(fn (array $line) => $line['left'])->all(),
                        'return_date' => $now->toDateString(),
                        'reason' => $goodsReturn['reason'],
                        'collected_by' => $goodsReturn['collected_by'] ?? null,
                        // the void's reason only when it says more than the slip's own reason
                        'remarks' => 'Order '.$order->orderNumber().' voided'.($reason !== \App\Domains\Billing\Models\GoodsReturnSlip::reasonText((string) $goodsReturn['reason']) ? ': '.$reason : ''),
                    ], $actor);
                    $returnSlips[] = (string) $slip->number;
                }
            }

            $order->update([
                'status' => QuotationStatus::Cancelled,
                'closed_at' => $now,
                'closed_reason' => 'Voided: '.$reason,
                'voided_at' => $now,
                'voided_by' => $actor->id,
                'void_reason' => $reason,
            ]);

            QuotationStatusLog::query()->create([
                'quotation_id' => $order->id,
                'from_status' => $from,
                'to_status' => QuotationStatus::Cancelled->value,
                'user_id' => $actor->id,
                'remarks' => 'Voided by '.$actor->name.' · '.$reason,
            ]);

            // the CSNs and their lorry jobs
            $csnIds = $order->consignmentNotes()->where('status', '!=', CsnStatus::Cancelled->value)->pluck('id');
            $order->consignmentNotes()->whereIn('id', $csnIds)->get()->each
                ->update(['status' => CsnStatus::Cancelled, 'cancelled_at' => $now]);

            $jobs = DeliveryOrder::query()->whereIn('consignment_note_id', $csnIds)
                ->where('status', '!=', DeliveryOrderStatus::Cancelled->value)->get();
            $jobs->each->update(['status' => DeliveryOrderStatus::Cancelled]);

            // the drivers' commission: the lines stay, voided; a batch not confirmed stops counting them
            $lines = CommissionLineItem::query()->whereIn('consignment_note_id', $csnIds)->whereNull('voided_at')->with('slip.batch')->get();

            foreach ($lines as $line) {
                $confirmed = $line->slip?->status === 'confirmed' || $line->slip?->batch?->status === 'confirmed';
                $line->update([
                    'voided_at' => $now,
                    'notes' => trim(($line->notes ? $line->notes.' · ' : '').'Order voided'),
                    ...($confirmed ? [] : ['is_eligible' => false, 'is_carry_forward' => false]),
                ]);
            }

            foreach ($lines->pluck('slip')->filter()->unique('id') as $slip) {
                if ($slip->status !== 'confirmed' && $slip->batch?->status !== 'confirmed') {
                    $this->slips->recalculate($slip);
                }
            }

            // a voided CSN that was billed: a Credit Note for it against its invoice / cash bill, made here (user,
            // 10 Dec 2026), so the bill's balance, the statement and the customer's credit used go down
            $creditNotes = [];
            $credited = [];

            $notesMade = [];
            $billsKept = [];
            $cancelledNow = [];
            $received = round((float) $order->payments()->where('status', '!=', 'cancelled')->sum('amount'), 2);
            $extraMoney = null;
            // the cancellation fee stays charged on the order's bill (client, 16 Dec 2026): what of it a bill has taken
            $feeLeft = (float) ($charge ?? 0);
            $feeOnBill = 0.0;
            $amended = [];

            // the bill of each CSN (client, via user 14 Dec 2026): within 3 days it is cancelled itself (the user
            // updates LHDN in the LHDN system), no Credit Note; older than 3 days it is fixed - a Credit Note when
            // "Create credit note?" is Yes, else it stays for the user to credit by hand
            foreach ($order->consignmentNotes()->whereIn('id', $csnIds)->get() as $csn) {
                $bill = \App\Domains\Billing\Actions\IssueCreditNote::invoiceOf($csn);

                if (! $bill || $bill->status === InvoiceStatus::Draft->value) {
                    continue;
                }

                $own = (int) $bill->consignment_note_id === (int) $csn->id;
                $fee = round(min($feeLeft, \App\Domains\Billing\Actions\IssueCreditNote::creditable($bill)), 2);

                if ($creditNote) {
                    // the bill stays; a Credit Note for it, less the cancellation fee
                    if ($note = $this->creditNotes->forVoidedCsn($csn, $actor, $reason, $fee)) {
                        $creditNotes[] = $note->number.' (RM '.number_format((float) $note->total_amount, 2).' off '.$note->invoice?->number.')';
                        $notesMade[] = $note;
                    }

                    $feeLeft = round($feeLeft - $fee, 2);
                    $feeOnBill = round($feeOnBill + $fee, 2);
                    $credited[] = (int) $bill->id;
                } elseif ($own && $fee > 0) {
                    // no Credit Note, a cancellation fee: the bill itself becomes the fee, its only item
                    $bill->lines()->delete();
                    $bill->lines()->create(['quotation_id' => $order->id, 'consignment_note_id' => $csn->id, 'description' => 'Cancellation Fee', 'amount' => $fee]);
                    $bill->update(['subtotal' => $fee, 'tax_amount' => 0, 'rounding_amount' => 0, 'total_amount' => $fee]);
                    \App\Domains\Billing\Actions\IssueCreditNote::refreshInvoice($bill->fresh());
                    $amended[] = $bill->number.' (now RM '.number_format($fee, 2).', Cancellation Fee)';
                    $feeLeft = round($feeLeft - $fee, 2);
                    $feeOnBill = round($feeOnBill + $fee, 2);
                    $credited[] = (int) $bill->id;
                } elseif ($own) {
                    $bill->update(['status' => InvoiceStatus::Cancelled->value]);
                    $cancelledNow[] = (string) $bill->number;
                    $credited[] = (int) $bill->id;
                } else {
                    // a bill of several CSNs, no Credit Note: changed by the user, not here
                    $billsKept[] = (string) $bill->number;
                    $credited[] = (int) $bill->id;
                }
            }

            // "Create refund note?" Yes: draft Refund Notes for what was paid - for the Credit Notes made, the rest
            // (or all of it, with no Credit Note) for the payments
            $refundNotes = [];

            // the cancellation fee taken on the bill is not paid back
            $received = round(max(0, $received - $feeOnBill), 2);

            if ($refundNote && $received > 0) {
                $refundable = $received;
                $remarks = 'Order '.$order->orderNumber().' voided: '.$reason;

                foreach ($notesMade as $note) {
                    $amount = round(min((float) $note->total_amount, $refundable), 2);

                    if ($amount <= 0) {
                        break;
                    }

                    $refund = app(\App\Domains\Billing\Actions\CreateRefundNote::class)->manual(['customer_id' => $note->customer_id, 'source' => 'c:'.$note->id, 'amount' => $amount, 'remarks' => $remarks], $actor, (int) $order->branch_id);
                    // the note of this order, so it shows the order's Goods Return Slips
                    $refund->quotation_id || $refund->update(['quotation_id' => $order->id]);
                    $refundNotes[] = $refund->number.' (RM '.number_format($amount, 2).')';
                    $refundable = round($refundable - $amount, 2);
                }

                foreach ($order->payments()->where('status', '!=', 'cancelled')->whereNotNull('customer_id')->orderBy('id')->get() as $payment) {
                    $amount = round(min((float) $payment->amount, $refundable), 2);

                    if ($amount <= 0) {
                        break;
                    }

                    $refund = app(\App\Domains\Billing\Actions\CreateRefundNote::class)->manual(['customer_id' => $payment->customer_id, 'source' => 'p:'.$payment->id, 'amount' => $amount, 'remarks' => $remarks], $actor, (int) $order->branch_id);
                    // the note of this order, so it shows the order's Goods Return Slips
                    $refund->quotation_id || $refund->update(['quotation_id' => $order->id]);
                    $refundNotes[] = $refund->number.' (RM '.number_format($amount, 2).')';
                    $refundable = round($refundable - $amount, 2);
                }
            }

            // no Refund Note: what was paid is the customer's extra money for another order (CustomerCredit), with or
            // without a Credit Note; it stays until it is used
            if (! $refundNote && $received > 0 && $order->customer_id) {
                \App\Domains\Billing\Models\CustomerCredit::query()->create([
                    'company_id' => $order->company_id,
                    'source_branch_id' => $order->branch_id,
                    'customer_id' => $order->customer_id,
                    'quotation_id' => $order->id,
                    'amount' => $received,
                    'status' => \App\Domains\Billing\Models\CustomerCredit::OPEN,
                    'reason' => $reason,
                    'created_by' => $actor->id,
                ]);
                $extraMoney = ['amount' => $received, 'until' => null];
            }

            // a Cash Bill / invoice no Credit Note was made for (the order had no CSN yet): cancelled once every order
            // on it is cancelled
            $invoices = Invoice::query()->withoutGlobalScopes()
                ->where(fn ($q) => $q->where('quotation_id', $order->id)->orWhereHas('quotations', fn ($w) => $w->where('quotations.id', $order->id)))
                ->where('status', '!=', InvoiceStatus::Cancelled->value)
                ->whereNotIn('id', $credited)
                ->get();
            $cancelled = $cancelledNow;

            foreach ($invoices as $invoice) {
                $live = $invoice->quotations()->where('quotations.status', '!=', QuotationStatus::Cancelled->value)->exists();

                if (! $live) {
                    $invoice->update(['status' => InvoiceStatus::Cancelled->value]);
                    $cancelled[] = (string) $invoice->number;
                }
            }

            // a payment still waiting for approval is cancelled; a received one stays as received
            PaymentSubmission::query()->where('quotation_id', $order->id)
                ->whereNotIn('status', [PaymentSubmissionStatus::Approved->value, PaymentSubmissionStatus::Rejected->value, PaymentSubmissionStatus::Cancelled->value])
                ->get()->each->update(['status' => PaymentSubmissionStatus::Cancelled]);

            // the enquiry (the order number): cancelled when none of its records is live
            if ($order->portal_enquiry_id) {
                $enquiry = PortalEnquiry::query()->withoutGlobalScopes()->find($order->portal_enquiry_id);
                $liveRecord = Quotation::query()->withoutGlobalScopes()->where('portal_enquiry_id', $order->portal_enquiry_id)
                    ->whereNotIn('status', [QuotationStatus::Cancelled->value, QuotationStatus::Superseded->value])->exists();

                if ($enquiry && ! $liveRecord) {
                    $enquiry->update(['status' => PortalEnquiryStatus::Cancelled]);
                }
            }

            // the customer is charged for the void (user, 10 Dec 2026): an Other Invoice of that amount
            // (client, 16 Dec 2026) only what no bill of the order took: an order not billed yet
            $chargeInvoice = null;
            $unbilledFee = $charge !== null ? round($feeLeft, 2) : 0.0;

            if ($charge !== null) {
                $order->forceFill(['void_fee' => $charge])->saveQuietly();
            }

            // a credit term order (client's list no. 17, via user 19 Dec 2026): no invoice now - the charge waits on
            // the order and Month-end Term Billing puts it on the customer's month-end invoice
            $feeAtMonthEnd = 0.0;

            if ($unbilledFee > 0 && $order->orderType() === \App\Enums\OrderType::Term) {
                $order->forceFill(['void_fee_pending' => $unbilledFee])->saveQuietly();
                $feeAtMonthEnd = $unbilledFee;
                $unbilledFee = 0.0;
            }

            if ($unbilledFee > 0) {
                $chargeInvoice = \App\Domains\Billing\Models\OtherInvoice::query()->create([
                    'company_id' => $order->company_id,
                    'branch_id' => $order->branch_id,
                    'customer_id' => $order->customer_id,
                    'invoice_date' => $now->toDateString(),
                    'charges_sst' => false,
                    'remarks' => 'Void charge · order '.$order->orderNumber(),
                    'created_by' => $actor->id,
                ]);
                $chargeInvoice->lines()->create([
                    'item_name' => 'Void charge',
                    'description' => 'Order '.$order->orderNumber().' voided: '.$reason,
                    'amount' => $unbilledFee,
                ]);
                $chargeInvoice->recalculate();
            }

            return [
                'charge_invoice' => $chargeInvoice ? ['id' => $chargeInvoice->id, 'number' => (string) $chargeInvoice->number, 'amount' => (float) $chargeInvoice->total_amount] : null,
                'csns' => $csnIds->count(),
                'jobs' => $jobs->count(),
                'commission_lines' => $lines->count(),
                'invoices' => $cancelled,
                'credit_notes' => $creditNotes,
                'refund_notes' => $refundNotes,
                'return_slips' => $returnSlips,
                'fee_at_month_end' => $feeAtMonthEnd,
                'extra_money' => $extraMoney,
                'bills_kept' => $billsKept,
                'bills_amended' => $amended,
                'fee_on_bill' => $feeOnBill,
                'payments_kept' => round((float) $order->payments()->where('status', '!=', 'cancelled')->sum('amount'), 2),
            ];
        });
    }
}
