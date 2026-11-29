<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One season of a competition. An edition is an entity: its QID is entities.wikidata_qid.
        Schema::create('editions', function (Blueprint $table) {
            $table->unsignedBigInteger('entity_id')->primary();
            // Fixed per table: with the composite FK below, an editions row can only point at an edition entity.
            $table->string('kind', 20)->storedAs("'edition'");
            $table->foreignId('competition_id')->constrained('competitions', 'entity_id');
            // 2022 or 2022-23 (App\Catalogue\Season); first_year and last_year are derived from it by the model.
            $table->string('season', 9);
            $table->unsignedSmallInteger('first_year');
            $table->unsignedSmallInteger('last_year');
            $table->foreignId('host_nation_id')->nullable()->constrained('nations', 'entity_id');
            $table->date('started_on')->nullable();
            $table->date('ended_on')->nullable();
            $table->timestamps();
            $table->unique(['competition_id', 'season']);
            $table->foreign(['entity_id', 'kind'])->references(['id', 'kind'])->on('entities');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('editions');
    }
};
