<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The tables whose rows are facts of a source (spells has its own migration). */
    private const TABLES = ['club_stadiums', 'honours', 'editions', 'edition_teams', 'squads'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                // Where the fact comes from (App\Enums\FactSource, App\Enums\Confirmation). Nullable: rows exist that
                // an import of #24 did not write (the content pack, the Wikidata snapshot of #17); the next
                // catalogue:sync fills every row it keeps.
                $table->string('source', 12)->nullable();
                $table->string('source_ref', 255)->nullable();
                $table->date('retrieved_at')->nullable();
                $table->string('second_source', 12)->nullable();
                $table->string('second_source_ref', 255)->nullable();
                $table->date('second_retrieved_at')->nullable();
                $table->string('confirmation', 11)->nullable();

                if ($name === 'editions') {
                    // started_on/ended_on hold day-precision dates only; the year and the month are set whenever the
                    // source knows them (App\Enums\DatePrecision). NULL: no date.
                    $table->smallInteger('started_year')->nullable()->after('started_on');
                    $table->unsignedTinyInteger('started_month')->nullable()->after('started_year');
                    $table->string('started_precision', 5)->nullable()->after('started_month');
                    $table->smallInteger('ended_year')->nullable()->after('ended_on');
                    $table->unsignedTinyInteger('ended_month')->nullable()->after('ended_year');
                    $table->string('ended_precision', 5)->nullable()->after('ended_month');
                }
            });
        }

        // Every edition date stored before this migration is a full date.
        foreach (['started', 'ended'] as $prefix) {
            DB::table('editions')->whereNotNull("{$prefix}_on")->update([
                "{$prefix}_year" => DB::raw("YEAR({$prefix}_on)"), "{$prefix}_month" => DB::raw("MONTH({$prefix}_on)"), "{$prefix}_precision" => 'day',
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $columns = ['source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation'];
                if ($name === 'editions') {
                    array_push($columns, 'started_year', 'started_month', 'started_precision', 'ended_year', 'ended_month', 'ended_precision');
                }
                $table->dropColumn($columns);
            });
        }
    }
};
