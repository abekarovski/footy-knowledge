<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duel_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('challenger_id')->constrained('users');
            $table->foreignId('opponent_id')->constrained('users');
            $table->string('status', 20);
            $table->timestamp('expires_at');
            $table->timestamp('answered_at')->nullable();
            $table->foreignId('duel_id')->nullable()->unique()->constrained('duels')->nullOnDelete();
            $table->foreignId('rematch_of_duel_id')->nullable()->constrained('duels')->nullOnDelete();
            // The invited player's bell entry. No foreign key: the notifications prune may delete it.
            $table->char('notification_id', 36)->nullable();
            $table->timestamps();
            $table->index(['challenger_id', 'status']);
            $table->index(['opponent_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duel_invites');
    }
};
