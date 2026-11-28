<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('words', function (Blueprint $table) {
            $table->id();
            $table->string('word', 16)->unique();
        });

        Schema::create('connection_sets', function (Blueprint $table) {
            $table->id();
            $table->string('title')->unique();
            $table->timestamps();
        });

        Schema::create('connection_pairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_set_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('left');
            $table->string('right');
            $table->unique(['connection_set_id', 'position']);
        });

        Schema::create('quiz_questions', function (Blueprint $table) {
            $table->id();
            $table->string('question')->unique();
            $table->json('options');
            $table->unsignedTinyInteger('correct_option');
            $table->timestamps();
        });

        Schema::create('step_puzzles', function (Blueprint $table) {
            $table->id();
            $table->string('answer')->unique();
            $table->json('aliases');
            $table->json('clues');
            $table->timestamps();
        });

        Schema::create('association_puzzles', function (Blueprint $table) {
            $table->id();
            $table->string('connection')->unique();
            $table->json('final_keys');
            $table->timestamps();
        });

        Schema::create('association_columns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('association_puzzle_id')->constrained()->cascadeOnDelete();
            $table->char('letter', 1);
            $table->json('clues');
            $table->string('solution');
            $table->json('aliases');
            $table->unique(['association_puzzle_id', 'letter']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('association_columns');
        Schema::dropIfExists('association_puzzles');
        Schema::dropIfExists('step_puzzles');
        Schema::dropIfExists('quiz_questions');
        Schema::dropIfExists('connection_pairs');
        Schema::dropIfExists('connection_sets');
        Schema::dropIfExists('words');
    }
};
