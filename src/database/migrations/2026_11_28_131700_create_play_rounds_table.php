<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('play_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('play_id')->constrained('plays')->cascadeOnDelete();
            $table->foreignId('round_id')->constrained('rounds');
            $table->json('state')->nullable();
            $table->integer('score')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['play_id', 'round_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('play_rounds');
    }
};
