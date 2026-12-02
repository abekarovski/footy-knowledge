<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One played match between two teams (a club or a national team each). The table is `matches`, the model
        // App\Models\FootballMatch (Match is a PHP keyword).
        Schema::create('matches', function (Blueprint $table) {
            $table->id();
            // The edition the match belongs to, when it is one of an imported edition (openfootball); NULL for the
            // internationals of martj42 that no edition covers.
            $table->foreignId('edition_id')->nullable()->constrained('editions', 'entity_id');
            // martj42's tournament name, as the source spells it.
            $table->string('tournament', 100)->nullable();
            // The round or matchday, as the source spells it (openfootball).
            $table->string('round', 100)->nullable();
            // Always a full day: a source without one writes no match. The year, month and precision are derived, so
            // they can never disagree with played_on; they exist for the "every date has a precision" rule.
            $table->date('played_on');
            $table->unsignedSmallInteger('played_year')->storedAs('YEAR(played_on)');
            $table->unsignedTinyInteger('played_month')->storedAs('MONTH(played_on)');
            $table->string('played_precision', 5)->storedAs("'day'");
            // A club or a national team: *_team_kind references team_kinds, (*_team_id, *_team_kind) entities(id, kind).
            $table->unsignedBigInteger('home_team_id');
            $table->string('home_team_kind', 20);
            $table->unsignedBigInteger('away_team_id');
            $table->string('away_team_kind', 20);
            // The score after extra time when the match had extra time, else after 90 minutes; never the shootout
            // (both sources: openfootball's et, else its score; martj42's score). *_ht is the half-time score, *_et
            // the score after extra time as openfootball gives it (null without extra time or from martj42 alone),
            // *_pens the shootout score.
            $table->unsignedSmallInteger('home_score');
            $table->unsignedSmallInteger('away_score');
            $table->unsignedSmallInteger('home_ht')->nullable();
            $table->unsignedSmallInteger('away_ht')->nullable();
            $table->unsignedSmallInteger('home_et')->nullable();
            $table->unsignedSmallInteger('away_et')->nullable();
            $table->unsignedSmallInteger('home_pens')->nullable();
            $table->unsignedSmallInteger('away_pens')->nullable();
            // martj42: played on neutral ground, where (city, country as the source spells them).
            $table->boolean('neutral')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('country', 100)->nullable();
            // Where the match comes from; every column is required, the second source only when two agree.
            $table->string('source', 12);
            $table->string('source_ref', 255);
            $table->date('retrieved_at');
            $table->string('second_source', 12)->nullable();
            $table->string('second_source_ref', 255)->nullable();
            $table->date('second_retrieved_at')->nullable();
            $table->string('confirmation', 11);
            $table->timestamps();
            // The same two teams meet once on a day in the sources; a second row would be a duplicate.
            $table->unique(['played_on', 'home_team_id', 'away_team_id'], 'matches_played_on_home_away_unique');
            $table->index(['home_team_id', 'home_team_kind'], 'matches_home_team_index');
            $table->index(['away_team_id', 'away_team_kind'], 'matches_away_team_index');
            $table->foreign(['home_team_id', 'home_team_kind'], 'matches_home_team_entity_foreign')->references(['id', 'kind'])->on('entities');
            $table->foreign('home_team_kind', 'matches_home_team_kind_foreign')->references('kind')->on('team_kinds');
            $table->foreign(['away_team_id', 'away_team_kind'], 'matches_away_team_entity_foreign')->references(['id', 'kind'])->on('entities');
            $table->foreign('away_team_kind', 'matches_away_team_kind_foreign')->references('kind')->on('team_kinds');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matches');
    }
};
