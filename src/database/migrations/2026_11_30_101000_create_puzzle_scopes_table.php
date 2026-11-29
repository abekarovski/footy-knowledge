<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The scopes a puzzle belongs to. Derived from puzzle_entities and scope_entities, never written by hand.
        Schema::create('puzzle_scopes', function (Blueprint $table) {
            $table->foreignId('puzzle_id')->constrained('puzzles')->cascadeOnDelete();
            $table->foreignId('scope_id')->constrained('scopes')->cascadeOnDelete();
            $table->primary(['puzzle_id', 'scope_id']);
            $table->index('scope_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('puzzle_scopes');
    }
};
