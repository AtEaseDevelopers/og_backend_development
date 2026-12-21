<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How a lorry's COD money was handed in: cash or bank in (client's Daily COD Closing Report, 22 Dec 2026). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cod_hand_ins') && ! Schema::hasColumn('cod_hand_ins', 'method')) {
            Schema::table('cod_hand_ins', function (Blueprint $table): void {
                $table->string('method', 20)->default('cash')->after('received_amount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cod_hand_ins', 'method')) {
            Schema::table('cod_hand_ins', fn (Blueprint $table) => $table->dropColumn('method'));
        }
    }
};
