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
            // Entity ids the puzzle is tagged with (scopes, coverage); puzzle_entities role tag is derived from it.
            $table->json('tags')->nullable()->after('difficulty');
        });
    }

    public function down(): void
    {
        // The tag links are derived from the column.
        DB::table('puzzle_entities')->where('role', 'tag')->delete();

        Schema::table('puzzles', function (Blueprint $table) {
            $table->dropColumn('tags');
        });
    }
};
