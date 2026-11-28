<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leaderboard_entries', function (Blueprint $table) {
            $table->id();
            $table->string('board', 10);
            // 2026-11-28, 2026-W48 or all.
            $table->string('period_key', 10);
            $table->foreignId('user_id')->constrained('users');
            $table->integer('score');
            $table->unsignedInteger('plays');
            $table->timestamp('updated_at')->nullable();
            $table->unique(['board', 'period_key', 'user_id']);
            $table->index(['board', 'period_key', 'score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leaderboard_entries');
    }
};
