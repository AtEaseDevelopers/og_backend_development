<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The billing address in parts (user, 1 Dec 2026): the customer portal's Company profile keys the address, city,
 * postcode and state in their own boxes. customers.address stays the whole address in one line (what every document
 * and page prints); these keep what was typed in each box (the postcode has its column already).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'address_street')) {
                $table->string('address_street', 1000)->nullable()->after('address');
            }
            if (! Schema::hasColumn('customers', 'city')) {
                $table->string('city', 100)->nullable()->after('address_street');
            }
            if (! Schema::hasColumn('customers', 'state')) {
                $table->string('state', 100)->nullable()->after('city');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            foreach (['address_street', 'city', 'state'] as $column) {
                if (Schema::hasColumn('customers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
