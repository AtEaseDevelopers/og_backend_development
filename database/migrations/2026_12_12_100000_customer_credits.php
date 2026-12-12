<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer's extra money (user, 12 Dec 2026): an order voided without a Credit Note keeps what was paid for it
 * with the company, for the customer's next order. Not used within 3 days: the Credit Note is made by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->index();
            $table->foreignId('source_branch_id')->nullable();
            $table->foreignId('customer_id')->index();
            // the voided order the money was paid for
            $table->foreignId('quotation_id')->index();
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('used_amount', 12, 2)->default(0);
            // until then the money can pay a new order; then the Credit Note is made
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('credit_note_made_at')->nullable();
            $table->string('status', 20)->default('open')->index();
            $table->string('reason', 500)->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credits');
    }
};
