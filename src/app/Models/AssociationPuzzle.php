<?php

namespace App\Models;

use Database\Factories\AssociationPuzzleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property list<list<string>> $final_keys
 */
#[Fillable(['connection', 'final_keys'])]
class AssociationPuzzle extends Model
{
    /** @use HasFactory<AssociationPuzzleFactory> */
    use HasFactory;

    /**
     * @return HasMany<AssociationColumn, $this>
     */
    public function columns(): HasMany
    {
        return $this->hasMany(AssociationColumn::class)->orderBy('letter');
    }

    protected function casts(): array
    {
        return ['final_keys' => 'array'];
    }
}
