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
 *   - its Cash Bill / invoice: Cancelled when every order on it is cancelled (a bill shared with a live order stays);
 *   - a payment already received stays in Payment Records as received (refunded or credited by hand); a payment
 *     still waiting for approval is cancelled.
 * Nothing is deleted.
 */
class VoidOrder
{
    public function __construct(private AdjustCommissionSlip $slips) {}

    public static function allowed(?Quotation $order, ?User $actor = null): bool
    {
        return $order !== null
            && $order->voided_at === null
            && ! in_array($order->status, [QuotationStatus::Cancelled, QuotationStatus::Superseded], true)
            && Permissions::allows('orders.void', $actor ?? auth()->user());
    }

    /**
     * @return array{csns: int, jobs: int, commission_lines: int, invoices: list<string>, payments_kept: float}
     */
    public function execute(Quotation $order, User $actor, string $reason): array
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Give the reason for voiding the order.');
        }

        if (! static::allowed($order, $actor)) {
            throw new InvalidArgumentException('This order cannot be voided.');
        }

        return DB::transaction(function () use ($order, $actor, $reason): array {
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

            // the Cash Bill / invoice: cancelled once every order on it is cancelled
            $invoices = Invoice::query()->withoutGlobalScopes()
                ->where(fn ($q) => $q->where('quotation_id', $order->id)->orWhereHas('quotations', fn ($w) => $w->where('quotations.id', $order->id)))
                ->where('status', '!=', InvoiceStatus::Cancelled->value)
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

            return [
                'csns' => $csnIds->count(),
                'jobs' => $jobs->count(),
                'commission_lines' => $lines->count(),
                'invoices' => $cancelled,
                'payments_kept' => round((float) $order->payments()->where('status', '!=', 'cancelled')->sum('amount'), 2),
            ];
        });
    }
}
