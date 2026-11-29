<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A rule over the catalogue: kind (App\Enums\ScopeKind) and its anchor entity, an era limited to editions
        // whose first year is in from_year..to_year.
        Schema::create('scopes', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 150);
            $table->string('kind', 20);
            $table->unsignedBigInteger('entity_id');
            // The kind the anchor must have (ScopeKind::anchorKind()); with the composite FK below the anchor can
            // only be an entity of that kind. An unknown kind gives NULL, which NOT NULL refuses.
            $table->string('anchor_kind', 20)->storedAs(
                "CASE kind WHEN 'competition' THEN 'competition' WHEN 'era' THEN 'competition' WHEN 'nation' THEN 'nation' WHEN 'club' THEN 'club' END"
            )->nullable(false);
            $table->unsignedSmallInteger('from_year')->nullable();
            $table->unsignedSmallInteger('to_year')->nullable();
            $table->timestamps();
            $table->foreign(['entity_id', 'anchor_kind'])->references(['id', 'kind'])->on('entities');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scopes');
    }
};
