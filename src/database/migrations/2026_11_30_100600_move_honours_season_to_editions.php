<?php

use App\Catalogue\EntityWriter;
use App\Catalogue\Season;
use App\Enums\EntityKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every season is checked before the first ALTER TABLE: MySQL commits DDL, so a season Edition cannot read
        // (Season::years) would otherwise leave edition_id behind and the next migrate would fail on it.
        $pairs = DB::table('honours')->select(['competition_id', 'season'])->distinct()
            ->orderBy('competition_id')->orderBy('season')->get();
        $unreadable = [];
        foreach ($pairs as $pair) {
            try {
                Season::years((string) $pair->season);
            } catch (InvalidArgumentException) {
                $unreadable[] = "competition $pair->competition_id season \"$pair->season\"";
            }
        }
        if ($unreadable !== []) {
            throw new RuntimeException('honours has seasons that are neither YYYY nor YYYY-YY: '.implode(', ', $unreadable)
                .'. Correct them in honours.season and run the migration again; nothing was changed.');
        }

        Schema::table('honours', function (Blueprint $table) {
            $table->unsignedBigInteger('edition_id')->nullable()->after('id');
        });

        // One edition per (competition_id, season), reused when it exists; the season text is kept as it is.
        foreach ($pairs as $pair) {
            $competitionId = (int) $pair->competition_id;
            $season = (string) $pair->season;
            $editionId = DB::table('editions')->where('competition_id', $competitionId)->where('season', $season)->value('entity_id');
            if ($editionId === null) {
                $competition = (string) DB::table('entities')->where('id', $competitionId)->value('name');
                $editionId = app(EntityWriter::class)->create(EntityKind::Edition, "$season $competition", [
                    'competition_id' => $competitionId, 'season' => $season,
                ])->id;
            }
            DB::table('honours')->where('competition_id', $competitionId)->where('season', $season)
                ->update(['edition_id' => $editionId]);
        }

        // The edition carries the competition and the season, so the two can never disagree with it.
        Schema::table('honours', function (Blueprint $table) {
            $table->dropForeign(['competition_id']);
            $table->dropUnique(['competition_id', 'season', 'winner_id']);
            $table->dropColumn(['competition_id', 'season']);
        });
        Schema::table('honours', function (Blueprint $table) {
            $table->unsignedBigInteger('edition_id')->nullable(false)->change();
            $table->unique(['edition_id', 'winner_id']);
            $table->foreign('edition_id')->references('entity_id')->on('editions');
        });
    }

    public function down(): void
    {
        Schema::table('honours', function (Blueprint $table) {
            $table->unsignedBigInteger('competition_id')->nullable()->after('id');
            $table->string('season', 9)->nullable()->after('winner_id');
        });

        // The edition entities stay.
        DB::table('honours')->join('editions', 'editions.entity_id', '=', 'honours.edition_id')->update([
            'honours.competition_id' => DB::raw('editions.competition_id'),
            'honours.season' => DB::raw('editions.season'),
        ]);

        Schema::table('honours', function (Blueprint $table) {
            $table->dropForeign(['edition_id']);
            $table->dropUnique(['edition_id', 'winner_id']);
            $table->dropColumn('edition_id');
        });
        Schema::table('honours', function (Blueprint $table) {
            $table->unsignedBigInteger('competition_id')->nullable(false)->change();
            $table->string('season', 9)->nullable(false)->change();
            $table->foreign('competition_id')->references('entity_id')->on('competitions');
            $table->unique(['competition_id', 'season', 'winner_id']);
        });
    }
};
