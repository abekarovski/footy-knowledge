<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Guest players: a users row without an email or a password, pruned by guests:prune once it is not seen any more.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The unique index of the email stays: MySQL allows any number of NULLs in it.
            $table->string('email')->nullable()->change();
            $table->boolean('guest')->default(false)->after('email_verified_at');
            // A guest's last request; null for an account.
            $table->timestamp('last_seen_at')->nullable()->after('guest');
            $table->index(['guest', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        // An email without an @ is no address, so nobody can log in to what was a guest.
        DB::table('users')->whereNull('email')->update(['email' => DB::raw("concat('guest-', id)")]);

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
            $table->dropIndex(['guest', 'last_seen_at']);
            $table->dropColumn(['guest', 'last_seen_at']);
        });
    }
};
