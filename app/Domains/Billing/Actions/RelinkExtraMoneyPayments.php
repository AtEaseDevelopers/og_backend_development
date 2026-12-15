<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\CustomerCredit;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Billing\Models\Receipt;
use App\Enums\PaymentMethod;
use Illuminate\Support\Facades\DB;

/**
 * Puts right the extra money records made 12-15 Dec 2026, before the rule of 15 Dec (user: "need update"): each was a
 * payment of its own - its own payment number, its own Cash Bill, one line with the money paid now. After this each
 * keeps the payment its money came from, has no payment number, and its order has one Cash Bill for the full amount.
 * Run once by the migration; running it again changes nothing.
 */
class RelinkExtraMoneyPayments
{
    /** @return int records put right */
    public function execute(): int
    {
        $done = 0;
        $records = PaymentSubmission::query()->withoutGlobalScopes()
            ->where('method', PaymentMethod::CustomerCredit->value)->whereNull('source_payment_id')->whereNotNull('payment_id')
            ->orderBy('id')->get()->groupBy('customer_id');

        foreach ($records as $customerId => $list) {
            // the money was taken from the oldest extra money first (SettleVoidCredit::use): walked in the same order,
            // each record is of the voided order its money starts at
            $credits = CustomerCredit::query()->withoutGlobalScopes()->where('customer_id', $customerId)->where('used_amount', '>', 0)->orderBy('id')->get()
                ->map(fn (CustomerCredit $credit) => ['order' => (int) $credit->quotation_id, 'left' => (float) $credit->used_amount])->all();

            foreach ($list as $record) {
                $need = (float) $record->amount;
                $order = null;

                foreach ($credits as &$credit) {
                    if ($credit['left'] < 0.005) {
                        continue;
                    }

                    $order ??= $credit['order'];
                    $take = min($need, $credit['left']);
                    $credit['left'] -= $take;
                    $need -= $take;

                    if ($need < 0.005) {
                        break;
                    }
                }

                unset($credit);

                if (! ($source = SettleVoidCredit::sourcePayment($order))) {
                    continue;
                }

                DB::transaction(function () use ($record, $source): void {
                    $record->forceFill(['source_payment_id' => $source->id, 'payment_group' => null])->saveQuietly();
                    Receipt::query()->where('payment_id', $record->payment_id)->delete();
                    $this->oneCashBill((int) $record->payment_id);
                });

                $done++;
            }
        }

        return $done;
    }

    /** The extra money's own Cash Bill is added to the order's other Cash Bill, which is then for the full amount. */
    private function oneCashBill(int $paymentId): void
    {
        $payment = Payment::query()->withoutGlobalScopes()->find($paymentId);
        $own = $payment ? Invoice::query()->withoutGlobalScopes()->where('payment_id', $payment->id)->where('type', 'cash_bill')->first() : null;
        $bill = $own ? Invoice::query()->withoutGlobalScopes()->where('quotation_id', $own->quotation_id)->where('type', 'cash_bill')
            ->where('id', '!=', $own->id)->where('status', '!=', 'cancelled')->orderBy('id')->first() : null;

        // nothing to join (the order was paid with extra money only), or the bill is already in the accounts
        if (! $own || ! $bill || ! in_array($own->autocount_sync_status, [null, '', 'not_synced'], true)) {
            return;
        }

        $bill->forceFill([
            'subtotal' => round((float) $bill->subtotal + (float) $own->subtotal, 2),
            'tax_amount' => round((float) $bill->tax_amount + (float) $own->tax_amount, 2),
            'rounding_amount' => round((float) $bill->rounding_amount + (float) $own->rounding_amount, 2),
            'total_amount' => round((float) $bill->total_amount + (float) $own->total_amount, 2),
        ])->saveQuietly();

        // the bill's line carries what was paid: now all of it
        if ($line = $bill->lines()->orderBy('id')->first()) {
            $line->forceFill(['amount' => round((float) $line->amount + (float) $own->lines()->sum('amount'), 2)])->saveQuietly();
        }

        Payment::query()->withoutGlobalScopes()->where('invoice_id', $own->id)->update(['invoice_id' => $bill->id]);
        $own->lines()->delete();
        $own->quotations()->detach();
        $own->delete();
    }
}
