<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commission of a chartered lorry by its size (client, 28 Nov 2026), per company: (price of one load - deduction) x
 * rate. Only the JB company has rates so far: 40 FT = (price - RM 50) x 90%, 30 FT = (price - RM 50) x 89%. A size
 * without a row (20 FT is still to come from the client) and every other product keep the normal commission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('chartered_commission_rates');
        Schema::create('chartered_commission_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // the size as CharteredLorryFit::size reads it from the product name: 40 + FT
            $table->decimal('size_value', 6, 2);
            $table->string('size_unit', 5)->default('FT');
            $table->decimal('deduction', 10, 2)->default(0);
            $table->decimal('rate_percent', 5, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            // a short name: the default one is over MySQL's 64 characters
            $table->unique(['company_id', 'size_value', 'size_unit'], 'chartered_rates_company_size_unique');
        });

        $companyId = DB::table('companies')->where('code', 'JB')->value('id');

        if ($companyId) {
            foreach ([[40, 90], [30, 89]] as [$size, $rate]) {
                DB::table('chartered_commission_rates')->insert([
                    'company_id' => $companyId, 'size_value' => $size, 'size_unit' => 'FT', 'deduction' => 50,
                    'rate_percent' => $rate, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chartered_commission_rates');
    }
};
