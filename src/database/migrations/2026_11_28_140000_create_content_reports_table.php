<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            // A report goes with its game (e2e:prune deletes plays).
            $table->foreignId('play_id')->constrained('plays')->cascadeOnDelete();
            $table->string('game', 20);
            // Null for Longest Word (no puzzle; the word is in the note).
            $table->foreignId('puzzle_id')->nullable()->constrained('puzzles');
            $table->string('target', 50);
            $table->text('note');
            $table->string('status', 20)->default('pending');
            $table->timestamps();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_reports');
    }
};
