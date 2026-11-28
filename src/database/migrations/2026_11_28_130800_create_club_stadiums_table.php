<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('club_stadiums', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained('clubs', 'entity_id');
            $table->foreignId('stadium_id')->constrained('stadiums', 'entity_id');
            $table->smallInteger('from_year')->nullable();
            $table->smallInteger('to_year')->nullable();
            $table->timestamps();
            $table->index('club_id');
            $table->index('stadium_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('club_stadiums');
    }
};
