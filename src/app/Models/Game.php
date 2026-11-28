<?php

namespace App\Models;

use App\Game\GameStatus;
use Carbon\CarbonImmutable;
use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property int $user_id
 * @property GameStatus $status
 * @property int $total_score
 * @property CarbonImmutable|null $finished_at
 */
#[Fillable(['user_id', 'status', 'total_score', 'finished_at'])]
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<GameRound, $this>
     */
    public function rounds(): HasMany
    {
        return $this->hasMany(GameRound::class);
    }

    public function isFinished(): bool
    {
        return $this->status === GameStatus::Finished;
    }

    protected function casts(): array
    {
        return [
            'status' => GameStatus::class,
            'total_score' => 'integer',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
