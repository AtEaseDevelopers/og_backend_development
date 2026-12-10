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
    public static function formSchema(): array
    {
        return [
            \Filament\Forms\Components\Textarea::make('reason')->label('Reason')->rows(2)->required()->maxLength(500),
            \Filament\Forms\Components\Toggle::make('charge')
                ->label('Charge the customer for this void?')
                ->helperText('Yes: an Other Invoice of the amount below is created for the customer.')
                ->live(),
            \Filament\Forms\Components\TextInput::make('charge_amount')
                ->label('Amount to charge (RM)')
                ->numeric()
                ->minValue(0.01)
                ->prefix('RM')
                ->required()
                ->visible(fn (\Filament\Forms\Get $get): bool => (bool) $get('charge')),
        ];
    }

    /** The amount to charge from the window's data; null when the customer is not charged. */
    public static function chargeOf(array $data): ?float
    {
        return ($data['charge'] ?? false) ? (float) ($data['charge_amount'] ?? 0) : null;
    }

    /** The notice after a void: what was done, with a button to open the void charge's invoice. */
    public static function notify(string $orderNumber, array $done): void
    {
        $parts = array_filter([
            $done['csns'] ? $done['csns'].' CSN cancelled' : null,
            $done['commission_lines'] ? $done['commission_lines'].' commission line(s) voided' : null,
            $done['invoices'] ? 'Bill '.implode(', ', $done['invoices']).' cancelled' : null,
            ($done['credit_notes'] ?? []) ? 'Credit Note '.implode(', ', $done['credit_notes']) : null,
            ($done['charge_invoice'] ?? null) ? 'Void charge: Other Invoice '.$done['charge_invoice']['number'].' · RM '.number_format($done['charge_invoice']['amount'], 2) : null,
            $done['payments_kept'] > 0 ? 'RM '.number_format($done['payments_kept'], 2).' already received stays in Payment Records' : null,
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
            && Permissions::allows('orders.void', $actor ?? auth()->user());
    }

    /**
     * @return array{csns: int, jobs: int, commission_lines: int, invoices: list<string>, credit_notes: list<string>, payments_kept: float}
     */
    public function execute(Quotation $order, User $actor, string $reason, ?float $charge = null): array
    {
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

        return DB::transaction(function () use ($order, $actor, $reason, $charge): array {
            $now = now();
            $from = $order->status->value;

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

            foreach ($order->consignmentNotes()->whereIn('id', $csnIds)->get() as $csn) {
                if ($note = $this->creditNotes->forVoidedCsn($csn, $actor, $reason)) {
                    $creditNotes[] = $note->number.' (RM '.number_format((float) $note->total_amount, 2).' off '.$note->invoice?->number.')';
                    $credited[] = (int) $note->invoice_id;
                }
            }

            // a Cash Bill / invoice no Credit Note was made for (the order had no CSN yet): cancelled once every order
            // on it is cancelled
            $invoices = Invoice::query()->withoutGlobalScopes()
                ->where(fn ($q) => $q->where('quotation_id', $order->id)->orWhereHas('quotations', fn ($w) => $w->where('quotations.id', $order->id)))
                ->where('status', '!=', InvoiceStatus::Cancelled->value)
                ->whereNotIn('id', $credited)
                ->get();
            $cancelled = [];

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
            $chargeInvoice = null;

            if ($charge !== null) {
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
                    'amount' => $charge,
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
                'payments_kept' => round((float) $order->payments()->where('status', '!=', 'cancelled')->sum('amount'), 2),
            ];
        });
    }
}
