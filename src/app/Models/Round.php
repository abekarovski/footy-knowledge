<?php

namespace App\Models;

use App\Enums\Game;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One game of a round set. payload is public (Longest Word letters, the Connections right column order); secret
 * (Longest Word seed and best word) never serialises.
 *
 * @property int $id
 * @property int $round_set_id
 * @property Game $game
 * @property int $position
 * @property array<string, mixed>|null $payload
 * @property array<string, mixed>|null $secret
 */
#[Fillable(['round_set_id', 'game', 'position', 'payload', 'secret'])]
#[Hidden(['secret'])]
class Round extends Model
{
    /**
     * @return BelongsTo<RoundSet, $this>
     */
    public function roundSet(): BelongsTo
    {
        return $this->belongsTo(RoundSet::class);
    }

    /**
     * @return HasMany<RoundPuzzle, $this>
     */
    public function roundPuzzles(): HasMany
    {
        return $this->hasMany(RoundPuzzle::class)->orderBy('position');
    }

    protected function casts(): array
    {
        return [
            'game' => Game::class,
            'position' => 'integer',
            'payload' => 'array',
            'secret' => 'array',
        ];
    }
}
