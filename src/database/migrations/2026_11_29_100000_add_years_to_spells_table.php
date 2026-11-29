<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spells', function (Blueprint $table) {
            // Wikidata often knows only the year of a spell: started_on/ended_on hold day-precision dates only,
            // these the year whenever one is known.
            $table->smallInteger('started_year')->nullable()->after('ended_on');
            $table->smallInteger('ended_year')->nullable()->after('started_year');
        });
    }

    public function down(): void
    {
        Schema::table('spells', function (Blueprint $table) {
            $table->dropColumn(['started_year', 'ended_year']);
        });
    }
};
