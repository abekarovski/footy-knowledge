<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            // born_on holds a day-precision birth date only; the year and month are set whenever the source knows
            // them, the precision (App\Enums\DatePrecision) says how much it knew. NULL: no birth date.
            $table->smallInteger('born_year')->nullable()->after('born_on');
            $table->unsignedTinyInteger('born_month')->nullable()->after('born_year');
            $table->string('born_precision', 5)->nullable()->after('born_month');
        });

        // Every birth date stored before this migration is a full date.
        DB::table('people')->whereNotNull('born_on')->update([
            'born_year' => DB::raw('YEAR(born_on)'), 'born_month' => DB::raw('MONTH(born_on)'), 'born_precision' => 'day',
        ]);
    }

    public function down(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->dropColumn(['born_year', 'born_month', 'born_precision']);
        });
    }
};
