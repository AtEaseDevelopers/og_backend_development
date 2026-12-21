<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suppliers (AutoCount creditors) synced in by the AutoCount plugin. Mirrors the parts of the customers table the
 * plugin fills; keyed on (company_id, code) so a re-sync updates the same row rather than duplicating it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 50)->nullable();
            $table->string('company_name');
            $table->string('name')->nullable();          // contact person (AutoCount Attention)
            $table->string('brn')->nullable()->index();
            $table->string('tin')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('phone_2')->nullable();
            $table->text('address')->nullable();
            $table->string('city')->nullable();
            $table->string('postcode')->nullable();
            $table->string('area')->nullable();
            $table->string('currency', 3)->default('MYR');
            $table->string('msic_code')->nullable();
            $table->string('gst_no')->nullable();
            $table->string('sst_registration_no')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();

            $table->index(['company_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
