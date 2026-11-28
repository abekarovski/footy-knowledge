<?php

namespace App\Models;

use App\Game\RoundType;
use Carbon\CarbonImmutable;
use Database\Factories\GameRoundFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $game_id
 * @property RoundType $type
 * @property int $score
 * @property CarbonImmutable|null $completed_at
 * @property array<string, mixed> $content
 * @property array<string, mixed> $state
 */
#[Fillable(['game_id', 'type', 'content', 'state', 'score', 'completed_at'])]
class GameRound extends Model
{
    /** @use HasFactory<GameRoundFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Game, $this>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    protected function casts(): array
    {
        return [
            'type' => RoundType::class,
            'content' => 'array',
            'state' => 'array',
            'score' => 'integer',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
