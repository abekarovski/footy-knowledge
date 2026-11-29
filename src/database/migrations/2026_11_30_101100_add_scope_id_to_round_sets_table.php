<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('round_sets', function (Blueprint $table) {
            // The scope the set's puzzles were picked from; null picks from all published puzzles.
            $table->foreignId('scope_id')->nullable()->after('daily_date')->constrained('scopes');
        });
    }

    public function down(): void
    {
        Schema::table('round_sets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scope_id');
        });
    }
};
