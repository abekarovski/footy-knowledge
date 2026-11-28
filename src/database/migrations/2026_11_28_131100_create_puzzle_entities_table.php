<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('puzzle_entities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('puzzle_id')->constrained('puzzles')->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained('entities');
            $table->string('role', 10);
            $table->unique(['puzzle_id', 'entity_id', 'role']);
            $table->index('entity_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('puzzle_entities');
    }
};
