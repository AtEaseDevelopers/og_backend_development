<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The edit of an order whose Cash Bill is paid is made first and waits for approval (client, 15 Dec 2026): the request
 * keeps what was keyed (payload, applied on approval) and what it changes (changes, shown to the approver).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_edit_requests', function (Blueprint $table): void {
            $table->json('payload')->nullable()->after('reason');
            $table->json('changes')->nullable()->after('payload');
        });
    }

    public function down(): void
    {
        Schema::table('order_edit_requests', fn (Blueprint $table) => $table->dropColumn(['payload', 'changes']));
    }
};
