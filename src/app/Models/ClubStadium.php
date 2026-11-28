<?php

namespace App\Models;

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
 */
#[Fillable(['club_id', 'stadium_id', 'from_year', 'to_year'])]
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
}
