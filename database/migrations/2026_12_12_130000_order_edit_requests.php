<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Edit of an order whose Cash Bill is paid needs an approval (user, 12 Dec 2026): one user asks, another user with
 * "Approve the edit of an order whose Cash Bill is paid" approves, then the first user may edit the order once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_edit_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('quotation_id')->index();
            $table->unsignedBigInteger('requested_by');
            $table->string('reason', 500);
            // pending, approved, rejected, used (the edit was saved)
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_edit_requests');
    }
};
