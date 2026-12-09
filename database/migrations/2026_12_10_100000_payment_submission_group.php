<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One payment for several orders of a customer is one line in Payment review (user, 10 Dec 2026): the payment
 * records made together for one customer share `payment_group`. The records already made together (same customer,
 * staff, method, payment date, keyed in within the same minute) are grouped here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_submissions', 'payment_group')) {
            Schema::table('payment_submissions', function (Blueprint $table) {
                $table->string('payment_group', 60)->nullable()->index();
            });
        }

        $groups = [];

        foreach (DB::table('payment_submissions')->whereNull('payment_group')->where('submitted_channel', 'admin')->whereNotNull('submitted_by')
            ->orderBy('id')->get(['id', 'customer_id', 'submitted_by', 'method', 'payment_date', 'reference', 'created_at']) as $row) {
            $groups[implode('|', [$row->customer_id, $row->submitted_by, $row->method, $row->payment_date, (string) $row->reference, substr((string) $row->created_at, 0, 16)])][] = $row->id;
        }

        $grouped = 0;

        foreach ($groups as $ids) {
            if (count($ids) > 1) {
                DB::table('payment_submissions')->whereIn('id', $ids)->update(['payment_group' => (string) Str::uuid()]);
                $grouped++;
            }
        }

        echo "  {$grouped} payment(s) of several orders shown as one line in Payment review.\n";
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_submissions', 'payment_group')) {
            Schema::table('payment_submissions', function (Blueprint $table) {
                $table->dropIndex(['payment_group']);
                $table->dropColumn('payment_group');
            });
        }
    }
};
