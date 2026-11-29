<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('puzzles', function (Blueprint $table) {
            // The competition, edition, club or national team the puzzle is about (App\Puzzles\PuzzleSchema::
            // CONTEXT_KINDS). Outside content and solution, so a new context never supersedes a played puzzle.
            $table->foreignId('context_id')->nullable()->after('facts_as_of')->constrained('entities');
        });
    }

    public function down(): void
    {
        // The context links are derived from the column.
        DB::table('puzzle_entities')->where('role', 'context')->delete();

        Schema::table('puzzles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('context_id');
        });
    }
};
