<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The entity kinds a team can have. Every table that names a team (spells, edition_teams, squads) references
        // it with team_kind, next to the (team_id, team_kind) FK to entities(id, kind): a team is a club or a
        // national team, never anything else.
        Schema::create('team_kinds', function (Blueprint $table) {
            $table->string('kind', 20)->primary();
        });

        DB::table('team_kinds')->insert([['kind' => 'club'], ['kind' => 'national_team']]);
    }

    public function down(): void
    {
        Schema::dropIfExists('team_kinds');
    }
};
