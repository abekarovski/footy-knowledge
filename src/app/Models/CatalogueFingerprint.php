<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What the catalogue was synced from: the fingerprint (App\Catalogue\SyncFingerprint) of the snapshot, the content
 * pack entities and the sync code of a real catalogue sync, and when it was first synced. App\Catalogue\CatalogueSync
 * writes a row in the sync's transaction when the fingerprint differs from the newest row's; the newest row is what
 * catalogue:sync and db:seed compare the current fingerprint with.
 *
 * @property int $id
 * @property string $fingerprint
 * @property CarbonImmutable $created_at
 */
#[Fillable(['fingerprint'])]
class CatalogueFingerprint extends Model
{
    public const UPDATED_AT = null;
}
