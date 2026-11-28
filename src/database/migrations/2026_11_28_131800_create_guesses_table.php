<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guesses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('play_round_id')->constrained('play_rounds')->cascadeOnDelete();
            // word, pair:<i>, q:<n>, step:<n>, A-D or F.
            $table->string('target', 16);
            $table->string('input', 100);
            $table->string('input_norm', 100);
            $table->boolean('accepted');
            // Signed: a wrong Quickfire answer is -5.
            $table->smallInteger('points');
            $table->timestamp('created_at')->nullable();
            $table->index('play_round_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guesses');
    }
};
