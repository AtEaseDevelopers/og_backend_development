<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create order: the window on create asks for a lorry and a transfer code (user, 10 Dec 2026). The lorry was kept on
 * the order already (lorry_id); the transfer code picked there is kept too, and goes on the order's CSN when created.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotations', 'transfer_code_id')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->unsignedBigInteger('transfer_code_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quotations', 'transfer_code_id')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->dropColumn('transfer_code_id');
            });
        }
    }
};
