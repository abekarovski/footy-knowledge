<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            // The Wikidata sitelink count (the entity's popularity) from the catalogue snapshot; null: no snapshot
            // gave one.
            $table->unsignedSmallInteger('sitelinks')->nullable()->after('wikidata_qid');
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropColumn('sitelinks');
        });
    }
};
