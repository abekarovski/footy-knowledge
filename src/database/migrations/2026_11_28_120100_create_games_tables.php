<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('games', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            $table->integer('total_score')->default(0);
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'total_score']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('game_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('game_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->json('content');
            $table->json('state');
            $table->integer('score')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['game_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_rounds');
        Schema::dropIfExists('games');
    }
};
