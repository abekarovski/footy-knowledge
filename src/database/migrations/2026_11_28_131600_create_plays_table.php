<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('round_set_id')->constrained('round_sets');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->integer('total_score')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'round_set_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plays');
    }
};
