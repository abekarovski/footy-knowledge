<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pending friend requests only: accept, decline and cancel delete the row (App\Friends\FriendGraph). No
        // cascades: the account delete removes these rows (App\Accounts\AccountDeleter).
        Schema::create('friend_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_id')->constrained('users');
            $table->foreignId('receiver_id')->constrained('users');
            $table->timestamps();
            $table->unique(['sender_id', 'receiver_id']);
            $table->index('receiver_id');
        });
        DB::statement('ALTER TABLE friend_requests ADD CONSTRAINT friend_requests_not_self CHECK (sender_id <> receiver_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('friend_requests');
    }
};
