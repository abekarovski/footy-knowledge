<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The penalty shootout that decided a match (martj42 shootouts.csv): at most one per match.
        Schema::create('shootouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            // A club or a national team: *_team_kind references team_kinds, (*_team_id, *_team_kind) entities(id, kind).
            $table->unsignedBigInteger('winner_team_id');
            $table->string('winner_team_kind', 20);
            // The side that shot first, when the source says; both columns NULL otherwise (a composite foreign key
            // with a NULL column is not checked, and the writer sets both or neither).
            $table->unsignedBigInteger('first_shooter_team_id')->nullable();
            $table->string('first_shooter_team_kind', 20)->nullable();
            $table->string('source', 12);
            $table->string('source_ref', 255);
            $table->date('retrieved_at');
            $table->string('second_source', 12)->nullable();
            $table->string('second_source_ref', 255)->nullable();
            $table->date('second_retrieved_at')->nullable();
            $table->string('confirmation', 11);
            $table->timestamps();
            $table->unique('match_id');
            $table->index(['winner_team_id', 'winner_team_kind'], 'shootouts_winner_team_index');
            $table->index(['first_shooter_team_id', 'first_shooter_team_kind'], 'shootouts_first_shooter_team_index');
            $table->foreign(['winner_team_id', 'winner_team_kind'], 'shootouts_winner_team_entity_foreign')->references(['id', 'kind'])->on('entities');
            $table->foreign('winner_team_kind', 'shootouts_winner_team_kind_foreign')->references('kind')->on('team_kinds');
            $table->foreign(['first_shooter_team_id', 'first_shooter_team_kind'], 'shootouts_first_shooter_entity_foreign')->references(['id', 'kind'])->on('entities');
            $table->foreign('first_shooter_team_kind', 'shootouts_first_shooter_kind_foreign')->references('kind')->on('team_kinds');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shootouts');
    }
};
