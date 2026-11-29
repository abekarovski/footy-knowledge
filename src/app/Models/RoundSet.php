<?php

namespace App\Models;

use App\Enums\RoundSetKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The shared content of one play-through: one play for solo, two for a duel, one per user for the daily set.
 *
 * @property int $id
 * @property RoundSetKind $kind
 * @property CarbonImmutable|null $daily_date
 * @property int|null $scope_id
 */
#[Fillable(['kind', 'daily_date', 'scope_id'])]
class RoundSet extends Model
{
    /**
     * @return HasMany<Round, $this>
     */
    public function rounds(): HasMany
    {
        return $this->hasMany(Round::class)->orderBy('position');
    }

    /**
     * @return HasMany<Play, $this>
     */
    public function plays(): HasMany
    {
        return $this->hasMany(Play::class);
    }

    /**
     * The scope the puzzles were picked from; null when they came from all published puzzles.
     *
     * @return BelongsTo<Scope, $this>
     */
    public function scope(): BelongsTo
    {
        return $this->belongsTo(Scope::class);
    }

    /**
     * @return HasOne<Duel, $this>
     */
    public function duel(): HasOne
    {
        return $this->hasOne(Duel::class);
    }

    protected function casts(): array
    {
        return [
            'kind' => RoundSetKind::class,
            'daily_date' => 'immutable_date',
        ];
    }
}
