<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lexicon_words', function (Blueprint $table) {
            $table->id();
            // A-Z only, 2 to 12 letters.
            $table->string('word', 12)->unique();
            $table->string('display', 60);
            $table->unsignedTinyInteger('length');
            $table->string('source', 20);
            // Set only when exactly one entity produces the word.
            $table->foreignId('entity_id')->nullable()->constrained('entities');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->index(['enabled', 'length']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lexicon_words');
    }
};
