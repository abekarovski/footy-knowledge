<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spells', function (Blueprint $table) {
            // How much of started_on/ended_on a source knows (App\Enums\DatePrecision): the day, the month or only the
            // year. started_on/ended_on hold day-precision dates only, started_year/ended_year the year whenever one is
            // known, started_month/ended_month the month at day and month precision. NULL: no date.
            $table->unsignedTinyInteger('started_month')->nullable()->after('started_year');
            $table->string('started_precision', 5)->nullable()->after('started_month');
            $table->unsignedTinyInteger('ended_month')->nullable()->after('ended_year');
            $table->string('ended_precision', 5)->nullable()->after('ended_month');

            // Wikidata P1350 and P1351 as the item states them. On a club spell: league appearances and goals only (no
            // cups, no internationals). On a national team spell: caps and international goals.
            $table->unsignedSmallInteger('league_apps')->nullable()->after('is_loan');
            $table->unsignedSmallInteger('league_goals')->nullable()->after('league_apps');

            // Where the spell comes from. Nullable: spells exist that an import of #24 did not write; the next
            // catalogue:sync fills every row it keeps.
            $table->string('source', 12)->nullable();
            $table->string('source_ref', 255)->nullable();
            $table->date('retrieved_at')->nullable();
            $table->string('second_source', 12)->nullable();
            $table->string('second_source_ref', 255)->nullable();
            $table->date('second_retrieved_at')->nullable();
            $table->string('confirmation', 11)->nullable();
        });

        // Spells stored before this migration: a day where started_on/ended_on is set, else a year where only the
        // year is known.
        DB::table('spells')->whereNotNull('started_on')
            ->update(['started_month' => DB::raw('MONTH(started_on)'), 'started_precision' => 'day']);
        DB::table('spells')->whereNull('started_on')->whereNotNull('started_year')->update(['started_precision' => 'year']);
        DB::table('spells')->whereNotNull('ended_on')
            ->update(['ended_month' => DB::raw('MONTH(ended_on)'), 'ended_precision' => 'day']);
        DB::table('spells')->whereNull('ended_on')->whereNotNull('ended_year')->update(['ended_precision' => 'year']);
    }

    public function down(): void
    {
        Schema::table('spells', function (Blueprint $table) {
            $table->dropColumn([
                'started_month', 'started_precision', 'ended_month', 'ended_precision', 'league_apps', 'league_goals',
                'source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
            ]);
        });
    }
};
