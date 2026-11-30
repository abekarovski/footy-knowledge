<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per pair of friends, the lower user id first (App\Models\Friendship::pair()): the unique index and
        // the CHECK together make a second row for the same pair impossible in either direction. No cascades: the
        // account delete removes these rows (App\Accounts\AccountDeleter).
        Schema::create('friendships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_one_id')->constrained('users');
            $table->foreignId('user_two_id')->constrained('users');
            $table->timestamps();
            $table->unique(['user_one_id', 'user_two_id']);
            $table->index('user_two_id');
        });
        DB::statement('ALTER TABLE friendships ADD CONSTRAINT friendships_ordered_pair CHECK (user_one_id < user_two_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('friendships');
    }
};
