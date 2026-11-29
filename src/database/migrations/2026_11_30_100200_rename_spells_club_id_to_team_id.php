<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spells', function (Blueprint $table) {
            $table->dropForeign(['club_id']);
            $table->dropIndex(['club_id']);
        });
        Schema::table('spells', function (Blueprint $table) {
            $table->renameColumn('club_id', 'team_id');
        });
        Schema::table('spells', function (Blueprint $table) {
            $table->string('team_kind', 20)->nullable()->after('team_id');
        });

        // Every spell stored before this migration is at a club.
        DB::table('spells')->update(['team_kind' => 'club']);

        Schema::table('spells', function (Blueprint $table) {
            // No default: every writer names the kind.
            $table->string('team_kind', 20)->nullable(false)->change();
            $table->index(['team_id', 'team_kind']);
            $table->foreign(['team_id', 'team_kind'])->references(['id', 'kind'])->on('entities');
            $table->foreign('team_kind')->references('kind')->on('team_kinds');
        });
    }

    public function down(): void
    {
        // A national team spell can't point at clubs; it is catalogue child data a sync recreates.
        DB::table('spells')->where('team_kind', '!=', 'club')->delete();

        Schema::table('spells', function (Blueprint $table) {
            $table->dropForeign(['team_kind']);
            $table->dropForeign(['team_id', 'team_kind']);
            $table->dropIndex(['team_id', 'team_kind']);
        });
        Schema::table('spells', function (Blueprint $table) {
            $table->dropColumn('team_kind');
        });
        Schema::table('spells', function (Blueprint $table) {
            $table->renameColumn('team_id', 'club_id');
        });
        Schema::table('spells', function (Blueprint $table) {
            $table->index('club_id');
            $table->foreign('club_id')->references('entity_id')->on('clubs');
        });
    }
};
