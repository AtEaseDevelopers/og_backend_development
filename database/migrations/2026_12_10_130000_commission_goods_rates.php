<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The company's commission % by the kind of goods, set on Commission Rules (user, 10 Dec 2026; before: fixed in the
 * code): a row per chartered lorry size and one row without a size for general / loose goods. KL starts with the
 * client's sheet: 10 FT 27, 15 FT 27, 20 FT 19, 30 FT 17.3, 40 FT 12.8, general 27.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_goods_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index();
            $table->string('size_label', 20)->nullable();
            $table->decimal('company_percent', 5, 2);
            $table->timestamps();
        });

        $companyId = DB::table('companies')->where('code', 'KL')->value('id');

        if ($companyId) {
            foreach ([['10 FT', 27], ['15 FT', 27], ['20 FT', 19], ['30 FT', 17.3], ['40 FT', 12.8], [null, 27]] as [$label, $percent]) {
                DB::table('commission_goods_rates')->insert(['company_id' => $companyId, 'size_label' => $label, 'company_percent' => $percent, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_goods_rates');
    }
};
