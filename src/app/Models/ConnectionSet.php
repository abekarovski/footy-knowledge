<?php

namespace App\Models;

use Database\Factories\ConnectionSetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['title'])]
class ConnectionSet extends Model
{
    /** @use HasFactory<ConnectionSetFactory> */
    use HasFactory;

    /**
     * @return HasMany<ConnectionPair, $this>
     */
    public function pairs(): HasMany
    {
        return $this->hasMany(ConnectionPair::class)->orderBy('position');
    }
}
