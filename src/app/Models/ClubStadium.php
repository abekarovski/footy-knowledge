<?php

namespace App\Models;

use App\Enums\Confirmation;
use App\Enums\FactSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A club's home stadium, optionally for a range of years.
 *
 * @property int $id
 * @property int $club_id
 * @property int $stadium_id
 * @property int|null $from_year
 * @property int|null $to_year
 * @property FactSource|null $source
 * @property string|null $source_ref
 * @property CarbonImmutable|null $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation|null $confirmation
 */
#[Fillable([
    'club_id', 'stadium_id', 'from_year', 'to_year',
    'source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
class ClubStadium extends Model
{
    /**
     * @return BelongsTo<Club, $this>
     */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class, 'club_id', 'entity_id');
    }

    /**
     * @return BelongsTo<Stadium, $this>
     */
    public function stadium(): BelongsTo
    {
        return $this->belongsTo(Stadium::class, 'stadium_id', 'entity_id');
    }

    protected function casts(): array
    {
        return [
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
