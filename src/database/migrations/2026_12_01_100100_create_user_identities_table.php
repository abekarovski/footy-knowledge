<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_identities', function (Blueprint $table) {
            $table->id();
            // No cascade: App\Accounts\AccountDeleter deletes the identities before the user.
            $table->foreignId('user_id')->constrained('users');
            $table->string('provider', 20);
            // Google: the sub claim, which stays when the Google email changes.
            $table->string('provider_user_id');
            $table->timestamps();
            $table->unique(['provider', 'provider_user_id']);
            // At most one identity per provider per account.
            $table->unique(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_identities');
    }
};
