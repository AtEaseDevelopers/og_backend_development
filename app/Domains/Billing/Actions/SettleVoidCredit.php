<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\CustomerCredit;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The customer's extra money of a voided order (CustomerCredit; user, 12 Dec 2026):
 *   - use(): a new order is paid with it, the oldest first; the voided order's Credit Note is made at the first use,
 *     so its Cash Bill / invoice no longer counts the money that moved to the new order;
 *   - creditNotes(): the Credit Note for the voided order's billed CSNs (the same as Void order makes when "Create
 *     credit note" is Yes);
 *   - expire(): rows past their 3 days get their Credit Note and stop being offered on Create order.
 */
class SettleVoidCredit
{
    public function __construct(private IssueCreditNote $issue) {}

    /**
     * Takes up to $amount of the customer's extra money; returns what was taken. $from gets each part taken:
     * the voided order it was of, and the amount.
     *
     * @param  list<array{quotation_id: int, amount: float}>  $from
     */
    public function use(int $customerId, float $amount, User $actor, array &$from = []): float
    {
        $left = round($amount, 2);

        if ($left <= 0) {
            return 0.0;
        }

        return DB::transaction(function () use ($customerId, $left, $actor, &$from): float {
            $taken = 0.0;

            foreach (CustomerCredit::query()->withoutGlobalScopes()->where('customer_id', $customerId)->usable()->orderBy('id')->lockForUpdate()->get() as $credit) {
                $part = round(min($left, $credit->balance()), 2);

                if ($part <= 0) {
                    continue;
                }

                $credit->used_amount = round((float) $credit->used_amount + $part, 2);
                $credit->status = $credit->balance() <= 0 ? CustomerCredit::USED : CustomerCredit::OPEN;
                $credit->save();

                $taken = round($taken + $part, 2);
                $from[] = ['quotation_id' => (int) $credit->quotation_id, 'amount' => $part];
                $left = round($left - $part, 2);

                if ($left <= 0) {
                    break;
                }
            }

            return $taken;
        });
    }

    /**
     * The payment the extra money of an order is of (user, 15 Dec 2026): the order's latest payment; when the order
     * was itself paid with extra money only, the payment that money came from.
     */
    public static function sourcePayment(?int $quotationId): ?\App\Domains\Billing\Models\Payment
    {
        if (! $quotationId) {
            return null;
        }

        $payment = \App\Domains\Billing\Models\Payment::query()->withoutGlobalScopes()->where('quotation_id', $quotationId)
            ->where('method', '!=', \App\Enums\PaymentMethod::CustomerCredit->value)->where('status', '!=', 'cancelled')->orderByDesc('id')->first();

        if ($payment) {
            return $payment;
        }

        $earlier = \App\Domains\Billing\Models\PaymentSubmission::query()->withoutGlobalScopes()->where('quotation_id', $quotationId)
            ->whereNotNull('source_payment_id')->orderByDesc('id')->value('source_payment_id');

        return $earlier ? \App\Domains\Billing\Models\Payment::query()->withoutGlobalScopes()->find($earlier) : null;
    }

    /** @return list<\App\Domains\Billing\Models\CreditNote> the Credit Notes made now (none when already made) */
    public function creditNotes(CustomerCredit $credit, User $actor): array
    {
        if ($credit->credit_note_made_at) {
            return [];
        }

        $notes = [];
        $csns = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $credit->quotation_id)->get();

        foreach ($csns as $csn) {
            if ($note = $this->issue->forVoidedCsn($csn, $actor, (string) ($credit->reason ?: 'order voided'))) {
                $notes[] = $note;
            }
        }

        $credit->forceFill(['credit_note_made_at' => now()])->save();

        return $notes;
    }

    /** @return int rows closed */
    public function expire(): int
    {
        $closed = 0;

        foreach (CustomerCredit::query()->withoutGlobalScopes()->where('status', CustomerCredit::OPEN)->whereNotNull('expires_at')->where('expires_at', '<=', now())->get() as $credit) {
            $actor = User::query()->find($credit->created_by) ?? User::query()->orderBy('id')->first();

            if (! $actor) {
                continue;
            }

            try {
                $this->creditNotes($credit, $actor);
                $credit->forceFill(['status' => CustomerCredit::CLOSED])->save();
                $closed++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $closed;
    }
}
