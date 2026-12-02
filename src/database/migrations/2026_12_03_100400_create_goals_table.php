<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A goal of a match, on the team it counts for (an own goal sits on the benefiting team, with the scorer from
        // the other side). Goals have no natural key (a player can score twice in a minute): replaceGoals() compares
        // them as a multiset.
        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            // A club or a national team: team_kind references team_kinds, (team_id, team_kind) entities(id, kind).
            $table->unsignedBigInteger('team_id');
            $table->string('team_kind', 20);
            // The scorer when the name resolved to one person; NULL otherwise (the name stays in scorer_name and the
            // goal on the review list), never a guess.
            $table->foreignId('person_id')->nullable()->constrained('people', 'entity_id');
            $table->string('scorer_name', 150);
            // The base minute (before "+") and the stoppage-time part after it; martj42 gives no stoppage.
            $table->unsignedSmallInteger('minute')->nullable();
            $table->unsignedSmallInteger('stoppage')->nullable();
            $table->boolean('penalty')->default(false);
            $table->boolean('own_goal')->default(false);
            $table->string('source', 12);
            $table->string('source_ref', 255);
            $table->date('retrieved_at');
            $table->string('second_source', 12)->nullable();
            $table->string('second_source_ref', 255)->nullable();
            $table->date('second_retrieved_at')->nullable();
            $table->string('confirmation', 11);
            $table->timestamps();
            $table->index('match_id');
            $table->index(['team_id', 'team_kind']);
            $table->foreign(['team_id', 'team_kind'])->references(['id', 'kind'])->on('entities');
            $table->foreign('team_kind')->references('kind')->on('team_kinds');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goals');
    }
};
