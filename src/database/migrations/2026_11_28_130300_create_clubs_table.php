<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clubs', function (Blueprint $table) {
            $table->unsignedBigInteger('entity_id')->primary();
            // Fixed per table: with the composite FK below, a club row can only point at a club entity.
            $table->string('kind', 20)->storedAs("'club'");
            $table->foreignId('nation_id')->nullable()->constrained('nations', 'entity_id');
            $table->string('city', 100)->nullable();
            $table->smallInteger('founded_year')->nullable();
            $table->timestamps();
            $table->foreign(['entity_id', 'kind'])->references(['id', 'kind'])->on('entities');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clubs');
    }
};
