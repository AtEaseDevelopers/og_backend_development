<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation Chart (user, 14 Dec 2026): each company's own chart, drawn on the page like a drawing board. One row
 * per company: its boxes and tables with where they sit, and the lines between them (App\...\OrgChart).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_charts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->unique();
            $table->json('data');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_charts');
    }
};
