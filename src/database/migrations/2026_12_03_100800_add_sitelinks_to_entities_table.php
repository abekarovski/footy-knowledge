<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            // The Wikidata sitelink count of the catalogue snapshot, the popularity measure. NULL: the entity is not
            // in the snapshot (or no catalogue sync has run since this column came).
            $table->unsignedSmallInteger('sitelinks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropColumn('sitelinks');
        });
    }
};
