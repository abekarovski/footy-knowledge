<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The people in a team's squad for an edition; the team is one of the edition's teams (edition_teams).
        Schema::create('squads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('edition_id');
            $table->unsignedBigInteger('team_id');
            $table->string('team_kind', 20);
            $table->foreignId('person_id')->constrained('people', 'entity_id');
            $table->unsignedTinyInteger('shirt_number')->nullable();
            $table->timestamps();
            $table->unique(['edition_id', 'team_id', 'person_id']);
            $table->index(['team_id', 'team_kind']);
            $table->foreign(['team_id', 'team_kind'])->references(['id', 'kind'])->on('entities');
            $table->foreign('team_kind')->references('kind')->on('team_kinds');
            $table->foreign(['edition_id', 'team_id', 'team_kind'])
                ->references(['edition_id', 'team_id', 'team_kind'])->on('edition_teams');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('squads');
    }
};
