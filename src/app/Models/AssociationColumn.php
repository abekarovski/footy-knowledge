<?php

namespace App\Models;

use Database\Factories\AssociationColumnFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property list<string> $clues
 * @property list<string> $aliases
 */
#[Fillable(['association_puzzle_id', 'letter', 'clues', 'solution', 'aliases'])]
class AssociationColumn extends Model
{
    /** @use HasFactory<AssociationColumnFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return BelongsTo<AssociationPuzzle, $this>
     */
    public function puzzle(): BelongsTo
    {
        return $this->belongsTo(AssociationPuzzle::class, 'association_puzzle_id');
    }

    protected function casts(): array
    {
        return [
            'clues' => 'array',
            'aliases' => 'array',
        ];
    }
}
