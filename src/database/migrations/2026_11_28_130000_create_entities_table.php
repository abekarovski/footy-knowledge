<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entities', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('name', 150);
            $table->string('wikidata_qid', 20)->nullable()->unique();
            $table->timestamps();
            // Target of the child tables' (entity_id, kind) foreign keys.
            $table->unique(['id', 'kind']);
            $table->index(['kind', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entities');
    }
};
