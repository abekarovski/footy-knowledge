<?php

namespace App\Models;

use App\Enums\Board;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's score on one board for one period: period_key is 2026-11-28 (daily), 2026-W48 (weekly) or all.
 *
 * @property int $id
 * @property Board $board
 * @property string $period_key
 * @property int $user_id
 * @property int $score
 * @property int $plays
 */
#[Fillable(['board', 'period_key', 'user_id', 'score', 'plays'])]
class LeaderboardEntry extends Model
{
    public const CREATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'board' => Board::class,
            'score' => 'integer',
            'plays' => 'integer',
        ];
    }
}
