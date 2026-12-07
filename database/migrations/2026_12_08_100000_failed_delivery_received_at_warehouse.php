<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A failed delivery's goods come back to the warehouse and wait for another lorry (client, 6 Dec 2026):
 *  - received_at / received_by / received_location: the admin scans the CSN, the goods are recorded as back;
 *  - lorry_id / job_sheet_id: the lorry and job that failed, kept (a reassignment moves the delivery to the new lorry);
 *  - reassigned_at / reassigned_by: who sent it out again, and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('failed_deliveries', function (Blueprint $table) {
            if (! Schema::hasColumn('failed_deliveries', 'received_at')) {
                $table->foreignId('lorry_id')->nullable()->after('driver_id')->constrained()->nullOnDelete();
                $table->foreignId('job_sheet_id')->nullable()->after('lorry_id')->constrained()->nullOnDelete();
                $table->timestamp('received_at')->nullable()->after('failed_at');
                $table->foreignId('received_by')->nullable()->after('received_at')->constrained('users')->nullOnDelete();
                $table->string('received_location')->nullable()->after('received_by');
                $table->timestamp('reassigned_at')->nullable()->after('received_location');
                $table->foreignId('reassigned_by')->nullable()->after('reassigned_at')->constrained('users')->nullOnDelete();
            }
        });

        // the failed deliveries still waiting, and the ones sent out as a new delivery: their delivery still is on the
        // lorry that failed
        $rows = DB::table('failed_deliveries')
            ->join('delivery_orders', 'delivery_orders.id', '=', 'failed_deliveries.delivery_order_id')
            ->whereNull('failed_deliveries.lorry_id')
            ->where(fn ($q) => $q->whereNull('failed_deliveries.replacement_do_id')->orWhere('failed_deliveries.reassignment_option', 'duplicate'))
            ->get(['failed_deliveries.id', 'delivery_orders.lorry_id', 'delivery_orders.job_sheet_id']);

        foreach ($rows as $row) {
            DB::table('failed_deliveries')->where('id', $row->id)->update(['lorry_id' => $row->lorry_id, 'job_sheet_id' => $row->job_sheet_id]);
        }

        // the ones already sent out again: the time is the last change of the record
        DB::table('failed_deliveries')->whereNotNull('replacement_do_id')->whereNull('reassigned_at')->update(['reassigned_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('failed_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lorry_id');
            $table->dropConstrainedForeignId('job_sheet_id');
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('reassigned_by');
            $table->dropColumn(['received_at', 'received_location', 'reassigned_at']);
        });
    }
};
