<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entity_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained('entities');
            $table->string('alias', 150);
            $table->string('alias_norm', 150);
            $table->string('type', 20);
            $table->timestamps();
            $table->unique(['entity_id', 'alias_norm']);
            $table->index('alias_norm');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_aliases');
    }
};
