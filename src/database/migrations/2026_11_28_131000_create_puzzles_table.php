<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('puzzles', function (Blueprint $table) {
            $table->id();
            $table->string('game', 20);
            $table->string('status', 20)->default('draft');
            $table->unsignedTinyInteger('difficulty')->nullable();
            $table->string('label', 150)->nullable();
            $table->json('content');
            $table->json('solution');
            $table->string('source', 20);
            $table->date('facts_as_of')->nullable();
            $table->foreignId('supersedes_id')->nullable()->constrained('puzzles');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['game', 'status', 'difficulty']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('puzzles');
    }
};
