<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The teams of an edition and how far each got; the winner has position 1.
        Schema::create('edition_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('edition_id')->constrained('editions', 'entity_id');
            // A club or a national team: team_kind references team_kinds, (team_id, team_kind) entities(id, kind).
            $table->unsignedBigInteger('team_id');
            $table->string('team_kind', 20);
            $table->unsignedSmallInteger('position')->nullable();
            // App\Enums\Stage.
            $table->string('stage', 20)->nullable();
            $table->unsignedSmallInteger('played')->nullable();
            $table->unsignedSmallInteger('won')->nullable();
            $table->unsignedSmallInteger('drawn')->nullable();
            $table->unsignedSmallInteger('lost')->nullable();
            $table->unsignedSmallInteger('goals_for')->nullable();
            $table->unsignedSmallInteger('goals_against')->nullable();
            $table->smallInteger('points')->nullable();
            $table->timestamps();
            // An entity has one kind, so this is unique per (edition_id, team_id); with team_kind it is the target
            // of the squads FK.
            $table->unique(['edition_id', 'team_id', 'team_kind']);
            $table->index(['team_id', 'team_kind']);
            $table->foreign(['team_id', 'team_kind'])->references(['id', 'kind'])->on('entities');
            $table->foreign('team_kind')->references('kind')->on('team_kinds');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('edition_teams');
    }
};
