<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('puzzles', function (Blueprint $table) {
            // What a Connections puzzle asks to match (App\Enums\PuzzleCategory); a round picks a category first.
            $table->string('category', 30)->nullable()->after('game');
            $table->index(['game', 'status', 'category']);
        });
    }

    public function down(): void
    {
        Schema::table('puzzles', function (Blueprint $table) {
            $table->dropIndex(['game', 'status', 'category']);
            $table->dropColumn('category');
        });
    }
};
