<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nations', function (Blueprint $table) {
            $table->unsignedBigInteger('entity_id')->primary();
            // Fixed per table: with the composite FK below, a nation row can only point at a nation entity.
            $table->string('kind', 20)->storedAs("'nation'");
            $table->char('fifa_code', 3)->nullable()->unique();
            $table->string('confederation', 10)->nullable();
            $table->timestamps();
            $table->foreign(['entity_id', 'kind'])->references(['id', 'kind'])->on('entities');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nations');
    }
};
