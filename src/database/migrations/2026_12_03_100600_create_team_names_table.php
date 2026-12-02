<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A name a team (a club or a national team) went by, for the range it was valid: a historical name
        // ("West Germany" for the German national team, 1949-05-23 to 1990-10-03). A range end is NULL when the name
        // has no start or no end. The names in entity_aliases stay what answer matching reads; these are for
        // identity resolution by date.
        Schema::create('team_names', function (Blueprint $table) {
            $table->id();
            // A club or a national team: team_kind references team_kinds, (team_id, team_kind) entities(id, kind).
            $table->unsignedBigInteger('team_id');
            $table->string('team_kind', 20);
            $table->string('name', 150);
            // valid_from_on/valid_to_on hold day-precision dates only; the year and the month are set whenever the
            // source knows them, the precision (App\Enums\DatePrecision) says how much it knew. A year-precision end
            // is never widened to a day.
            $table->date('valid_from_on')->nullable();
            $table->smallInteger('valid_from_year')->nullable();
            $table->unsignedTinyInteger('valid_from_month')->nullable();
            $table->string('valid_from_precision', 5)->nullable();
            $table->date('valid_to_on')->nullable();
            $table->smallInteger('valid_to_year')->nullable();
            $table->unsignedTinyInteger('valid_to_month')->nullable();
            $table->string('valid_to_precision', 5)->nullable();
            // The range as one comparable text ("1949-5-23/1990-10-3", "1971--/1997--" for two years, "--/--" for none),
            // so one unique key covers a range with open ends and with year-precision ends (a unique key over nullable
            // columns would admit duplicates). It holds the day of valid_*_on, not the date.
            $table->string('range_key', 40)->storedAs(
                "CONCAT(IFNULL(valid_from_year, ''), '-', IFNULL(valid_from_month, ''), '-', IFNULL(DAY(valid_from_on), ''), '/',"
                ."IFNULL(valid_to_year, ''), '-', IFNULL(valid_to_month, ''), '-', IFNULL(DAY(valid_to_on), ''))"
            );
            $table->string('source', 12);
            $table->string('source_ref', 255);
            $table->date('retrieved_at');
            $table->string('second_source', 12)->nullable();
            $table->string('second_source_ref', 255)->nullable();
            $table->date('second_retrieved_at')->nullable();
            $table->string('confirmation', 11);
            $table->timestamps();
            $table->unique(['team_id', 'name', 'range_key'], 'team_names_team_name_range_unique');
            $table->index(['team_id', 'team_kind']);
            $table->foreign(['team_id', 'team_kind'])->references(['id', 'kind'])->on('entities');
            $table->foreign('team_kind')->references('kind')->on('team_kinds');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_names');
    }
};
