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
            // The Wikidata QIDs the puzzle involves; puzzle_entities rows with role tag are derived from them
            // (App\Puzzles\PuzzleTags).
            $table->json('tags')->nullable()->after('difficulty');
            // The content sync looks every pack item up by (game, source, label) with a row lock.
            $table->index(['game', 'source', 'label']);
        });
    }

    public function down(): void
    {
        // The tag links are derived from the column.
        DB::table('puzzle_entities')->where('role', 'tag')->delete();

        Schema::table('puzzles', function (Blueprint $table) {
            $table->dropIndex(['game', 'source', 'label']);
            $table->dropColumn('tags');
        });
    }
};
