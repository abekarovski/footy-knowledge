<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_set_id')->unique()->constrained('round_sets');
            $table->foreignId('challenger_id')->constrained('users');
            $table->foreignId('opponent_id')->nullable()->constrained('users');
            $table->string('status', 20);
            $table->foreignId('winner_id')->nullable()->constrained('users');
            $table->timestamps();
            $table->index('challenger_id');
            $table->index('opponent_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duels');
    }
};
