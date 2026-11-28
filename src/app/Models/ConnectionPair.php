<?php

namespace App\Models;

use Database\Factories\ConnectionPairFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['connection_set_id', 'position', 'left', 'right'])]
class ConnectionPair extends Model
{
    /** @use HasFactory<ConnectionPairFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return BelongsTo<ConnectionSet, $this>
     */
    public function set(): BelongsTo
    {
        return $this->belongsTo(ConnectionSet::class, 'connection_set_id');
    }

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
