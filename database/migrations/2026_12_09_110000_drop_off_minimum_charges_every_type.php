<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Drop-off Minimum Charges (user, 9 Dec 2026): every company gets a row for every drop-off type, at RM 0 and active;
 * Construction Site keeps its amount, RM 80 when the company has none yet. The charges now apply on Create order
 * and Create quotation (App\Support\OrderMinimumCharge, App\Support\QuoteExtraCharges). "Default" has no row.
 */
return new class extends Migration
{
    private const TYPES = ['supermarket', 'construction', 'household', 'hospital', 'hotel', 'own_company', 'port', 'factory', 'other'];

    public function up(): void
    {
        $branches = DB::table('companies')->whereNotNull('branch_id')->pluck('branch_id')->unique();

        foreach ($branches as $branchId) {
            foreach (self::TYPES as $type) {
                $row = DB::table('drop_off_min_charges')->where('branch_id', $branchId)->where('drop_off_type', $type)->orderBy('id')->first();
                $construction = $type === 'construction';

                if (! $row) {
                    DB::table('drop_off_min_charges')->insert([
                        'branch_id' => $branchId,
                        'drop_off_type' => $type,
                        'minimum_charge' => $construction ? 80 : 0,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    continue;
                }

                DB::table('drop_off_min_charges')->where('id', $row->id)->update([
                    'minimum_charge' => $construction ? ((float) $row->minimum_charge > 0 ? $row->minimum_charge : 80) : 0,
                    'is_active' => true,
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // the rows stay: the amounts before are not kept
    }
};
