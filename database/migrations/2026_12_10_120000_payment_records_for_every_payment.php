<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every payment is a line of Payment Records (user, 10 Dec 2026: the one payment page): the payments recorded
 * straight away before this - against an invoice, a CSN at the counter, a driver's COD collection - get their line,
 * approved as recorded. A payment approved from a payment record has its line already.
 */
return new class extends Migration
{
    public function up(): void
    {
        $added = 0;

        DB::table('payments')
            ->whereNull('payment_submission_id')
            ->where('status', '!=', 'cancelled')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_submissions')->whereColumn('payment_submissions.payment_id', 'payments.id'))
            ->orderBy('id')
            ->chunkById(200, function ($payments) use (&$added) {
                foreach ($payments as $payment) {
                    DB::table('payment_submissions')->insert([
                        'company_id' => $payment->company_id,
                        'branch_id' => $payment->source_branch_id,
                        'quotation_id' => null,
                        'invoice_id' => $payment->invoice_id,
                        'customer_id' => $payment->customer_id,
                        'submitted_by' => $payment->received_by,
                        'submitted_channel' => $payment->driver_id && $payment->method === 'cod' ? 'driver' : 'counter',
                        'amount' => $payment->amount,
                        'payment_date' => substr((string) $payment->created_at, 0, 10) ?: now()->toDateString(),
                        'method' => $payment->method,
                        'reference' => $payment->reference,
                        'remarks' => $payment->remarks,
                        'status' => 'approved',
                        'level2_by' => $payment->received_by,
                        'level2_at' => $payment->created_at,
                        'payment_id' => $payment->id,
                        'created_at' => $payment->created_at,
                        'updated_at' => $payment->created_at,
                    ]);

                    $added++;
                }
            });

        echo "  {$added} earlier payment(s) added to Payment Records.\n";
    }

    public function down(): void
    {
        // the lines stay: they are the payments' own records
    }
};
