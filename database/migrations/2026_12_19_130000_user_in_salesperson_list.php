<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Master Data -> Users (user, 19 Dec 2026): a switch per user, like "Allow register link" - off, the user is not
// offered in the Salesperson selection fields (their orders and customers keep them).
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'in_salesperson_list')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('in_salesperson_list')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'in_salesperson_list')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('in_salesperson_list');
            });
        }
    }
};
