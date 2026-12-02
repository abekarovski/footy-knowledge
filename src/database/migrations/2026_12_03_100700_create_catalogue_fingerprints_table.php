<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the catalogue was last synced from (App\Catalogue\SyncFingerprint): one row per real sync that found a
        // fingerprint other than the newest row's, written in the sync's own transaction. catalogue:sync and db:seed
        // skip a sync whose fingerprint equals the newest row's.
        Schema::create('catalogue_fingerprints', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 64);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_fingerprints');
    }
};
