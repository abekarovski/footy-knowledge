<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The ids of the entities a puzzle involves; puzzle_entities rows with role tag are derived from it.
        Schema::table('puzzles', function (Blueprint $table) {
            $table->json('tags')->nullable()->after('difficulty');
        });
    }

    public function down(): void
    {
        Schema::table('puzzles', function (Blueprint $table) {
            $table->dropColumn('tags');
        });
    }
};
