<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Commission batch (client, 17 Dec 2026): a pickup subsheet without a commission amount is not a row of the batch.
 * The RM 0.00 pickup lines of the batches still in draft are hidden (a confirmed batch stays as it was); no amount
 * changes. New batches hide them when they are generated.
 */
return new class extends Migration
{
    private const REASON = 'Pickup without a commission amount';

    public function up(): void
    {
        $hidden = DB::table('commission_line_items')
            ->where('is_hidden', false)
            ->where('amount', 0)
            ->where(fn ($query) => $query->whereNull('system_amount')->orWhere('system_amount', 0))
            ->whereIn('delivery_order_id', DB::table('subsheets')->where('task_type', 'incoming_psi')->whereNotNull('delivery_order_id')->select('delivery_order_id'))
            ->whereIn('commission_slip_id', DB::table('commission_slips')
                ->whereIn('commission_batch_id', DB::table('commission_batches')->where('status', 'draft')->select('id'))
                ->select('id'))
            ->update(['is_hidden' => true, 'hidden_reason' => self::REASON]);

        echo "  {$hidden} pickup line(s) without a commission amount hidden in draft commission batches.\n";
    }

    public function down(): void
    {
        DB::table('commission_line_items')->where('hidden_reason', self::REASON)->update(['is_hidden' => false, 'hidden_reason' => null]);
    }
};
