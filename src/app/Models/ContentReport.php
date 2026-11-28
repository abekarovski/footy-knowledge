<?php

namespace App\Models;

use App\Enums\Game;
use App\Enums\ReportStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A player's "Report a problem" on a round, reviewed with content:reports. target is q:<n> (Quickfire question),
 * word:<WORD> (Longest Word; the word is also at the start of note) or round; puzzle_id is the puzzle it points
 * at, null for Longest Word.
 *
 * @property int $id
 * @property int $user_id
 * @property int $play_id
 * @property Game $game
 * @property int|null $puzzle_id
 * @property string $target
 * @property string $note
 * @property ReportStatus $status
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Fillable(['user_id', 'play_id', 'game', 'puzzle_id', 'target', 'note', 'status'])]
class ContentReport extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['status' => 'pending'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Play, $this>
     */
    public function play(): BelongsTo
    {
        return $this->belongsTo(Play::class);
    }

    /**
     * @return BelongsTo<Puzzle, $this>
     */
    public function puzzle(): BelongsTo
    {
        return $this->belongsTo(Puzzle::class);
    }

    protected function casts(): array
    {
        return [
            'game' => Game::class,
            'status' => ReportStatus::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
