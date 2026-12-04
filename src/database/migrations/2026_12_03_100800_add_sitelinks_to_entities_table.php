<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            // The number of Wikidata sitelinks of the entity's item (catalogue:sync): its popularity. NULL: no
            // catalogue snapshot has given one.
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
