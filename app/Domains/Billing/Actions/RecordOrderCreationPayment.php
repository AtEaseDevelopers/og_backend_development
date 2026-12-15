<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Quotation\Actions\AcceptQuotation;
use App\Domains\Quotation\Models\Quotation;
use App\Enums\OrderType;
use App\Models\User;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The payment recorded while creating an order (Create order → "Record payment now", user, 20 Oct 2026): each Cash
 * record of the new order is confirmed for the customer (admin recorded), paid in full and — once the payment is
 * approved — billed, which issues its Cash Bill and creates its CSN. The same steps as the order page: Customer
 * accepted, then Add payment (SubmitPaymentEvidence + ReviewPaymentSubmission). A Cash / Pay at Counter payment
 * still needs a second user's approval before billing (two approval levels).
 */
class RecordOrderCreationPayment
{
    public function __construct(
        private AcceptQuotation $accept,
        private SubmitPaymentEvidence $submit,
        private ReviewPaymentSubmission $review,
        private SettleVoidCredit $voidCredit,
    ) {}

    /**
     * @param  Collection<int, Quotation>  $records  the records of the order just created
     * @param  array{method: string, payment_date: string, reference?: ?string, receipt_paths?: list<string>, amount?: ?float}  $payment  amount: the order's part of a short payment (null = in full), paid to its Cash records in turn; a record paid less than its total is a partial payment (it stays Pending payment)
     * @return list<array{number: string, ok: bool, message: string}>
     */
    public function execute(Collection $records, array $payment, User $actor): array
    {
        $results = [];
        $budget = isset($payment['amount']) ? round((float) $payment['amount'], 2) : null;
        // the customer's extra money of a voided order used on this order (user, 12 Dec 2026): taken first, a payment
        // record of its own (method Extra money); the rest of the record is paid as entered
        $creditBudget = round((float) ($payment['credit'] ?? 0), 2);

        foreach ($records as $record) {
            $record = $record->fresh();

            if (! $record || $record->orderType() !== OrderType::Cash) {
                continue;
            }

            $total = round((float) $record->total_amount, 2);
            $creditPay = round(min($creditBudget, $total), 2);
            $pay = $budget === null ? round($total - $creditPay, 2) : round(min($budget, $total - $creditPay), 2);

            // nothing left of a short payment for this record: it waits for its payment
            if ($pay <= 0 && $creditPay <= 0) {
                continue;
            }

            $budget = $budget === null ? null : round($budget - $pay, 2);
            $partial = $pay + $creditPay < $total - 0.004;

            try {
                $confirmed = $this->accept->execute(
                    $record,
                    AcceptQuotation::CHANNEL_ADMIN,
                    null,
                    $actor,
                    'Paid when the order was created',
                    recordedByStaff: true,
                )->fresh();

                $from = [];

                if ($creditPay > 0) {
                    $creditPay = $this->voidCredit->use((int) $confirmed->customer_id, $creditPay, $actor, $from);
                    $creditBudget = round($creditBudget - $creditPay, 2);
                }

                if ($creditPay > 0) {
                    // not a payment of its own (user, 15 Dec 2026): the money is of the voided order's payment, so
                    // the record keeps that payment (no new payment number, not a line of Payment Records) and
                    // stays out of the group of the money paid now
                    foreach ($from as $part) {
                        $source = SettleVoidCredit::sourcePayment($part['quotation_id']);
                        $fromCredit = $this->submit->execute($confirmed, [
                            'amount' => $part['amount'],
                            'method' => \App\Enums\PaymentMethod::CustomerCredit->value,
                            'payment_date' => $payment['payment_date'] ?? now()->toDateString(),
                            'payment_group' => $source ? null : ($payment['payment_group'] ?? null),
                            'remarks' => 'Extra money of a voided order used. Recorded when the order was created.',
                        ], $actor, 'admin');

                        if ($source) {
                            $fromCredit->forceFill(['source_payment_id' => $source->id])->saveQuietly();
                        }

                        $creditResult = $this->review->approve($fromCredit->fresh(), $actor);
                    }

                    if ($pay <= 0) {
                        $billing = $creditResult['billing'] ?? null;
                        $results[] = [
                            'number' => $record->number,
                            'ok' => ($billing['ok'] ?? true) !== false,
                            'message' => 'paid RM '.number_format($creditPay, 2).' with the extra money'.($partial ? ' of RM '.number_format($total, 2).' (partial · stays Pending payment)' : '')
                                .(($billing['ok'] ?? null) === true ? ' · Cash Bill issued' : '')
                                .(($billing['ok'] ?? null) === false ? ' · billing failed: '.($billing['error'] ?? 'see the order') : ''),
                        ];

                        continue;
                    }
                }

                $paths = array_values(array_filter($payment['receipt_paths'] ?? []));
                $submission = $this->submit->execute($confirmed, [
                    'amount' => $pay,
                    'method' => $payment['method'],
                    'payment_date' => $payment['payment_date'],
                    'reference' => filled($payment['reference'] ?? null) ? trim((string) $payment['reference']) : null,
                    'receipt_path' => $paths[0] ?? null,
                    'receipt_paths' => $paths !== [] ? $paths : null,
                    'payment_group' => $payment['payment_group'] ?? null,
                    'remarks' => ($partial ? 'Partial payment (RM '.number_format($pay, 2).' of RM '.number_format($total, 2).').' : 'Full payment.').' Recorded when the order was created.',
                ], $actor, 'admin');

                if ($submission->requiresTwoApprovals()) {
                    $this->review->verify($submission, $actor);
                    $results[] = ['number' => $record->number, 'ok' => true, 'message' => 'paid RM '.number_format((float) $submission->amount, 2).($partial ? ' of RM '.number_format($total, 2).' (partial)' : '').' · verified · a second user approves it'.($partial ? '' : ' to create the CSN')];

                    continue;
                }

                $result = $this->review->approve($submission, $actor);
                $billing = $result['billing'] ?? null;

                $results[] = [
                    'number' => $record->number,
                    'ok' => ($billing['ok'] ?? true) !== false,
                    'message' => 'paid RM '.number_format((float) $submission->amount, 2).($partial ? ' of RM '.number_format($total, 2).' (partial · stays Pending payment)' : '').match (true) {
                        // a Customer Drop Off is billed but its CSN waits for the goods (Pending item)
                        ($billing['ok'] ?? null) === true => collect($billing['csns'] ?? [])->isEmpty()
                            ? ' · Cash Bill issued · CSN once the goods arrive (Pending item)'
                            : ' · Cash Bill issued, CSN created',
                        ($billing['ok'] ?? null) === false => ' · billing failed: '.($billing['error'] ?? 'see the order'),
                        default => '',
                    },
                ];
            } catch (Throwable $e) {
                $results[] = ['number' => $record->number, 'ok' => false, 'message' => $e->getMessage()];
            }
        }

        return $results;
    }
}
