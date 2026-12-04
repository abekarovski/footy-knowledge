<?php

namespace App\Models;

use App\Enums\EntityKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Any catalogue entity. The kind-specific columns live in one child table per kind (people, clubs, nations,
 * stadiums, competitions, editions, national_teams); write entities through App\Catalogue\EntityWriter so the child row always exists.
 *
 * @property int $id
 * @property EntityKind $kind
 * @property string $name
 * @property string|null $wikidata_qid
 * @property int|null $sitelinks the Wikidata sitelink count from the catalogue snapshot, the entity's popularity
 */
#[Fillable(['kind', 'name', 'wikidata_qid', 'sitelinks'])]
class Entity extends Model
{
    /**
     * @return HasOne<Person, $this>
     */
    public function person(): HasOne
    {
        return $this->hasOne(Person::class, 'entity_id');
    }

    /**
     * @return HasOne<Club, $this>
     */
    public function club(): HasOne
    {
        return $this->hasOne(Club::class, 'entity_id');
    }

    /**
     * @return HasOne<Nation, $this>
     */
    public function nation(): HasOne
    {
        return $this->hasOne(Nation::class, 'entity_id');
    }

    /**
     * @return HasOne<Stadium, $this>
     */
    public function stadium(): HasOne
    {
        return $this->hasOne(Stadium::class, 'entity_id');
    }

    /**
     * @return HasOne<Competition, $this>
     */
    public function competition(): HasOne
    {
        return $this->hasOne(Competition::class, 'entity_id');
    }

    /**
     * @return HasOne<Edition, $this>
     */
    public function edition(): HasOne
    {
        return $this->hasOne(Edition::class, 'entity_id');
    }

    /**
     * @return HasOne<NationalTeam, $this>
     */
    public function nationalTeam(): HasOne
    {
        return $this->hasOne(NationalTeam::class, 'entity_id');
    }

    /**
     * @return HasMany<EntityAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(EntityAlias::class);
    }

    /**
     * @return HasMany<PuzzleEntity, $this>
     */
    public function puzzleLinks(): HasMany
    {
        return $this->hasMany(PuzzleEntity::class);
    }

    /** The child row for this entity's kind. */
    public function details(): Person|Club|Nation|Stadium|Competition|Edition|NationalTeam|null
    {
        return match ($this->kind) {
            EntityKind::Person => $this->person,
            EntityKind::Club => $this->club,
            EntityKind::Nation => $this->nation,
            EntityKind::Stadium => $this->stadium,
            EntityKind::Competition => $this->competition,
            EntityKind::Edition => $this->edition,
            EntityKind::NationalTeam => $this->nationalTeam,
        };
    }

    protected function casts(): array
    {
        return [
            'kind' => EntityKind::class,
            'sitelinks' => 'integer',
        ];
    }
}
