<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The entities inside a scope. Derived from the scope's rule, never written by hand.
        Schema::create('scope_entities', function (Blueprint $table) {
            $table->foreignId('scope_id')->constrained('scopes')->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained('entities');
            $table->primary(['scope_id', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scope_entities');
    }
};
