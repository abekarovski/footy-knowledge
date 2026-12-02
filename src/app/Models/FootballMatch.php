<?php

namespace App\Models;

use App\Enums\Confirmation;
use App\Enums\DatePrecision;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A played match on the `matches` table (the class is not called Match: a PHP keyword) between a home and an away
 * team, each a club or a national team (team_id and team_kind; the database refuses any other kind).
 * played_year, played_month and played_precision are generated from played_on (always a day) and read only.
 * home_score/away_score are the score after extra time when the match had extra time, else after 90 minutes, never
 * the shootout (openfootball's et, else its score; martj42's score), home_et/away_et the score after extra time as
 * openfootball gives it, home_pens/away_pens the shootout.
 * Write matches through App\Catalogue\EntityWriter::replaceMatches().
 *
 * @property int $id
 * @property int|null $edition_id
 * @property string|null $tournament
 * @property string|null $round
 * @property CarbonImmutable $played_on
 * @property int $played_year
 * @property int $played_month
 * @property DatePrecision $played_precision
 * @property int $home_team_id
 * @property EntityKind $home_team_kind
 * @property int $away_team_id
 * @property EntityKind $away_team_kind
 * @property int $home_score
 * @property int $away_score
 * @property int|null $home_ht
 * @property int|null $away_ht
 * @property int|null $home_et
 * @property int|null $away_et
 * @property int|null $home_pens
 * @property int|null $away_pens
 * @property bool|null $neutral
 * @property string|null $city
 * @property string|null $country
 * @property FactSource $source
 * @property string $source_ref
 * @property CarbonImmutable $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation $confirmation
 */
#[Fillable([
    'edition_id', 'tournament', 'round', 'played_on', 'home_team_id', 'home_team_kind', 'away_team_id', 'away_team_kind',
    'home_score', 'away_score', 'home_ht', 'away_ht', 'home_et', 'away_et', 'home_pens', 'away_pens', 'neutral', 'city',
    'country', 'source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
class FootballMatch extends Model
{
    protected $table = 'matches';

    /**
     * @return BelongsTo<Edition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class, 'edition_id', 'entity_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function homeTeam(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'home_team_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function awayTeam(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'away_team_id');
    }

    /**
     * @return HasMany<Goal, $this>
     */
    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class, 'match_id');
    }

    /**
     * @return HasOne<Shootout, $this>
     */
    public function shootout(): HasOne
    {
        return $this->hasOne(Shootout::class, 'match_id');
    }

    protected function casts(): array
    {
        return [
            'played_on' => 'immutable_date',
            'played_year' => 'integer',
            'played_month' => 'integer',
            'played_precision' => DatePrecision::class,
            'home_team_kind' => EntityKind::class,
            'away_team_kind' => EntityKind::class,
            'home_score' => 'integer',
            'away_score' => 'integer',
            'home_ht' => 'integer',
            'away_ht' => 'integer',
            'home_et' => 'integer',
            'away_et' => 'integer',
            'home_pens' => 'integer',
            'away_pens' => 'integer',
            'neutral' => 'boolean',
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
