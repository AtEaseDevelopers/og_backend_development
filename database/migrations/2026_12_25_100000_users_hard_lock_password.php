<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The hard lock's own password (client's answer to proposal no. 26, via user 25 Dec 2026): the one person who may
 * set or open the hard lock keys a password of her own, apart from the sign-in password. Kept hashed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('hard_lock_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('hard_lock_password');
        });
    }
};
