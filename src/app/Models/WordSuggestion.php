<?php

namespace App\Models;

use App\Enums\SuggestionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A word a player wants Longest Word to accept, reviewed before it reaches lexicon_words.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $round_id
 * @property string $word
 * @property SuggestionStatus $status
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 */
#[Fillable(['user_id', 'round_id', 'word', 'status', 'reviewed_by', 'reviewed_at'])]
class WordSuggestion extends Model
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
     * @return BelongsTo<Round, $this>
     */
    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    protected function casts(): array
    {
        return [
            'status' => SuggestionStatus::class,
            'reviewed_at' => 'immutable_datetime',
        ];
    }
}
