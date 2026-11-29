<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('national_teams', function (Blueprint $table) {
            $table->unsignedBigInteger('entity_id')->primary();
            // Fixed per table: with the composite FK below, a national_teams row can only point at a national team entity.
            $table->string('kind', 20)->storedAs("'national_team'");
            $table->foreignId('nation_id')->nullable()->constrained('nations', 'entity_id');
            // men or women (App\Enums\TeamGender).
            $table->string('gender', 5);
            $table->timestamps();
            $table->foreign(['entity_id', 'kind'])->references(['id', 'kind'])->on('entities');
            $table->index(['nation_id', 'gender']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('national_teams');
    }
};
