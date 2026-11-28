<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_set_id')->constrained('round_sets')->cascadeOnDelete();
            $table->string('game', 20);
            $table->unsignedTinyInteger('position');
            $table->json('payload')->nullable();
            $table->json('secret')->nullable();
            $table->timestamps();
            $table->unique(['round_set_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rounds');
    }
};
