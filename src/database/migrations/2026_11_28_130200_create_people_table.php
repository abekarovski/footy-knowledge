<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('people', function (Blueprint $table) {
            $table->unsignedBigInteger('entity_id')->primary();
            // Fixed per table: with the composite FK below, a person row can only point at a person entity.
            $table->string('kind', 20)->storedAs("'person'");
            $table->date('born_on')->nullable();
            $table->foreignId('nation_id')->nullable()->constrained('nations', 'entity_id');
            $table->string('position', 20)->nullable();
            $table->string('foot', 10)->nullable();
            $table->timestamps();
            $table->foreign(['entity_id', 'kind'])->references(['id', 'kind'])->on('entities');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('people');
    }
};
