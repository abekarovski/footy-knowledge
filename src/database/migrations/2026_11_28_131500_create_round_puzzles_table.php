<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('round_puzzles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_id')->constrained('rounds')->cascadeOnDelete();
            $table->foreignId('puzzle_id')->constrained('puzzles');
            $table->unsignedTinyInteger('position');
            $table->unique(['round_id', 'position']);
            $table->index('puzzle_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('round_puzzles');
    }
};
