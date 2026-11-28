<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('honours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competition_id')->constrained('competitions', 'entity_id');
            $table->foreignId('winner_id')->constrained('entities');
            // 2022 or 2022-23.
            $table->string('season', 9);
            $table->timestamps();
            $table->unique(['competition_id', 'season', 'winner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('honours');
    }
};
