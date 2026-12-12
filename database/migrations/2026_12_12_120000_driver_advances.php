<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Advance (user, 12 Dec 2026): a record page under Subcom Loans - which driver was advanced how much, and when. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_advances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('source_branch_id')->nullable();
            $table->date('advance_date');
            $table->unsignedBigInteger('driver_id')->index();
            $table->string('driver_name');
            $table->decimal('amount', 15, 2);
            $table->decimal('repaid_amount', 15, 2)->default(0);
            $table->string('paid_by', 30)->nullable();
            $table->string('reference')->nullable();
            $table->string('reason')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_advances');
    }
};
