<?php

namespace App\Catalogue;

use App\Enums\AliasType;
use App\Enums\Confirmation;
use App\Enums\DatePrecision;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\SpellRole;
use App\Enums\Stage;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Competition;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\FootballMatch;
use App\Models\Goal;
use App\Models\Honour;
use App\Models\Nation;
use App\Models\NationalTeam;
use App\Models\Person;
use App\Models\Shootout;
use App\Models\Spell;
use App\Models\Squad;
use App\Models\Stadium;
use App\Models\TeamName;
use App\Support\TextNormalizer;
use BackedEnum;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only way catalogue entities are written: the entities row, its child row and its name alias go in
 * together, so no entity exists without its child row and its canonical name in entity_aliases.
 *
 * Aliases are strings (type nickname) or ['alias' => string, 'type' => AliasType]. An alias whose norm() is
 * already one of the entity's aliases is skipped. A name or alias longer than CatalogueSnapshot::NAME_NORM_MAX after
 * TextNormalizer::norm() (the length of entity_aliases.alias_norm) is refused before any write.
 *
 * Entities are never deleted here. The fact rows (spells, club_stadiums, matches, goals, shootouts, team_names,
 * edition_teams, squads, honours) are child data of the catalogue snapshots: the replace* methods make the rows of
 * one owner (a person, a club, a match, an edition, a date range) exactly the given rows and write only what differs.
 * A fact's team is a club or a national team (team_id, team_kind). Every fact row can carry its provenance: source,
 * source_ref, retrieved_at, second_source, second_source_ref, second_retrieved_at and confirmation. Provenance is
 * required on matches, goals, shootouts and team_names, optional (null) on the other tables. Every key of a row that
 * a caller leaves out is null. Dates come as the parts of a snapshot date: `<x>_on` (a day-precision date only),
 * `<x>_year`, `<x>_month` and `<x>_precision`.
 *
 * The *Key() methods give what two rows are compared on (every column but the id; CatalogueSync compares stored and
 * wanted rows by it), the *Row() methods turn a stored model into a row.
 *
 * @phpstan-type ProvenanceRow array{source?: FactSource|null, source_ref?: string|null, retrieved_at?: string|null, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation?: Confirmation|null}
 * @phpstan-type SpellRow array{team_id: int, team_kind: EntityKind, started_on: ?string, ended_on: ?string, started_year: ?int, ended_year: ?int, is_loan: bool, started_month?: ?int, started_precision?: ?DatePrecision, ended_month?: ?int, ended_precision?: ?DatePrecision, league_apps?: ?int, league_goals?: ?int, source?: FactSource|null, source_ref?: string|null, retrieved_at?: string|null, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation?: Confirmation|null}
 * @phpstan-type ClubStadiumRow array{stadium_id: int, from_year: ?int, to_year: ?int, source?: FactSource|null, source_ref?: string|null, retrieved_at?: string|null, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation?: Confirmation|null}
 * @phpstan-type MatchRow array{edition_id?: ?int, tournament?: ?string, round?: ?string, played_on: string, home_team_id: int, home_team_kind: EntityKind, away_team_id: int, away_team_kind: EntityKind, home_score: int, away_score: int, home_ht?: ?int, away_ht?: ?int, home_et?: ?int, away_et?: ?int, home_pens?: ?int, away_pens?: ?int, neutral?: ?bool, city?: ?string, country?: ?string, source: FactSource, source_ref: string, retrieved_at: string, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation: Confirmation}
 * @phpstan-type GoalRow array{team_id: int, team_kind: EntityKind, person_id?: ?int, scorer_name: string, minute?: ?int, stoppage?: ?int, penalty?: bool, own_goal?: bool, source: FactSource, source_ref: string, retrieved_at: string, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation: Confirmation}
 * @phpstan-type ShootoutRow array{match_id: int, winner_team_id: int, winner_team_kind: EntityKind, first_shooter_team_id?: ?int, first_shooter_team_kind?: ?EntityKind, source: FactSource, source_ref: string, retrieved_at: string, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation: Confirmation}
 * @phpstan-type TeamNameRow array{name: string, valid_from_on?: ?string, valid_from_year?: ?int, valid_from_month?: ?int, valid_from_precision?: ?DatePrecision, valid_to_on?: ?string, valid_to_year?: ?int, valid_to_month?: ?int, valid_to_precision?: ?DatePrecision, source: FactSource, source_ref: string, retrieved_at: string, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation: Confirmation}
 * @phpstan-type EditionTeamRow array{team_id: int, team_kind: EntityKind, position?: ?int, stage?: ?Stage, played?: ?int, won?: ?int, drawn?: ?int, lost?: ?int, goals_for?: ?int, goals_against?: ?int, points?: ?int, source?: FactSource|null, source_ref?: string|null, retrieved_at?: string|null, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation?: Confirmation|null}
 * @phpstan-type SquadRow array{team_id: int, team_kind: EntityKind, person_id: int, shirt_number?: ?int, source?: FactSource|null, source_ref?: string|null, retrieved_at?: string|null, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation?: Confirmation|null}
 * @phpstan-type HonourRow array{winner_id: int, source?: FactSource|null, source_ref?: string|null, retrieved_at?: string|null, second_source?: FactSource|null, second_source_ref?: string|null, second_retrieved_at?: string|null, confirmation?: Confirmation|null}
 */
class EntityWriter
{
    /** Rows per INSERT of the replace* methods: matches have about 30 columns, MySQL takes 65 535 placeholders. */
    private const INSERT_CHUNK = 500;

    /**
     * What replaceSpells() compares two spells on.
     *
     * @param  SpellRow  $row
     */
    public static function spellKey(array $row): string
    {
        return implode('|', [
            $row['team_id'], $row['team_kind']->value, $row['started_on'] ?? '-', $row['ended_on'] ?? '-', $row['started_year'] ?? '-', $row['ended_year'] ?? '-',
            $row['is_loan'] ? 1 : 0,
        ]).'|'.self::key([
            $row['started_month'] ?? null, $row['started_precision'] ?? null, $row['ended_month'] ?? null, $row['ended_precision'] ?? null,
            $row['league_apps'] ?? null, $row['league_goals'] ?? null, ...self::provenanceParts($row),
        ]);
    }

    /**
     * A stored player spell as a replaceSpells() row.
     *
     * @return SpellRow
     */
    public static function spellRow(Spell $spell): array
    {
        return [
            'team_id' => $spell->team_id,
            'team_kind' => $spell->team_kind,
            'started_on' => $spell->started_on?->format('Y-m-d'),
            'ended_on' => $spell->ended_on?->format('Y-m-d'),
            'started_year' => $spell->started_year,
            'ended_year' => $spell->ended_year,
            'is_loan' => $spell->is_loan,
            'started_month' => $spell->started_month,
            'started_precision' => $spell->started_precision,
            'ended_month' => $spell->ended_month,
            'ended_precision' => $spell->ended_precision,
            'league_apps' => $spell->league_apps,
            'league_goals' => $spell->league_goals,
            ...self::provenanceOf($spell),
        ];
    }

    /**
     * What replaceClubStadiums() compares two rows on.
     *
     * @param  ClubStadiumRow  $row
     */
    public static function clubStadiumKey(array $row): string
    {
        return implode('|', [$row['stadium_id'], $row['from_year'] ?? '-', $row['to_year'] ?? '-']).'|'.self::key(self::provenanceParts($row));
    }

    /**
     * A stored club_stadiums row as a replaceClubStadiums() row.
     *
     * @return ClubStadiumRow
     */
    public static function clubStadiumRow(ClubStadium $row): array
    {
        return ['stadium_id' => $row->stadium_id, 'from_year' => $row->from_year, 'to_year' => $row->to_year, ...self::provenanceOf($row)];
    }

    /**
     * What replaceMatches() compares two matches on: every column but the id. (Two matches are the same match when
     * played_on and both team ids are the same; matchIdentity() is that.)
     *
     * @param  MatchRow  $row
     */
    public static function matchKey(array $row): string
    {
        return self::key([
            $row['played_on'], $row['home_team_id'], $row['home_team_kind'], $row['away_team_id'], $row['away_team_kind'],
            $row['edition_id'] ?? null, $row['tournament'] ?? null, $row['round'] ?? null, $row['home_score'], $row['away_score'],
            $row['home_ht'] ?? null, $row['away_ht'] ?? null, $row['home_et'] ?? null, $row['away_et'] ?? null,
            $row['home_pens'] ?? null, $row['away_pens'] ?? null, $row['neutral'] ?? null, $row['city'] ?? null, $row['country'] ?? null,
            ...self::provenanceParts($row),
        ]);
    }

    /**
     * A stored match as a replaceMatches() row.
     *
     * @return MatchRow
     */
    public static function matchRow(FootballMatch $match): array
    {
        return [
            'edition_id' => $match->edition_id,
            'tournament' => $match->tournament,
            'round' => $match->round,
            'played_on' => $match->played_on->format('Y-m-d'),
            'home_team_id' => $match->home_team_id,
            'home_team_kind' => $match->home_team_kind,
            'away_team_id' => $match->away_team_id,
            'away_team_kind' => $match->away_team_kind,
            'home_score' => $match->home_score,
            'away_score' => $match->away_score,
            'home_ht' => $match->home_ht,
            'away_ht' => $match->away_ht,
            'home_et' => $match->home_et,
            'away_et' => $match->away_et,
            'home_pens' => $match->home_pens,
            'away_pens' => $match->away_pens,
            'neutral' => $match->neutral,
            'city' => $match->city,
            'country' => $match->country,
            'source' => $match->source,
            'source_ref' => $match->source_ref,
            'retrieved_at' => $match->retrieved_at->format('Y-m-d'),
            'second_source' => $match->second_source,
            'second_source_ref' => $match->second_source_ref,
            'second_retrieved_at' => $match->second_retrieved_at?->format('Y-m-d'),
            'confirmation' => $match->confirmation,
        ];
    }

    /**
     * What replaceGoals() compares two goals on: every column but the id and the match.
     *
     * @param  GoalRow  $row
     */
    public static function goalKey(array $row): string
    {
        return self::key([
            $row['team_id'], $row['team_kind'], $row['person_id'] ?? null, $row['scorer_name'], $row['minute'] ?? null,
            $row['stoppage'] ?? null, $row['penalty'] ?? false, $row['own_goal'] ?? false, ...self::provenanceParts($row),
        ]);
    }

    /**
     * A stored goal as a replaceGoals() row.
     *
     * @return GoalRow
     */
    public static function goalRow(Goal $goal): array
    {
        return [
            'team_id' => $goal->team_id,
            'team_kind' => $goal->team_kind,
            'person_id' => $goal->person_id,
            'scorer_name' => $goal->scorer_name,
            'minute' => $goal->minute,
            'stoppage' => $goal->stoppage,
            'penalty' => $goal->penalty,
            'own_goal' => $goal->own_goal,
            'source' => $goal->source,
            'source_ref' => $goal->source_ref,
            'retrieved_at' => $goal->retrieved_at->format('Y-m-d'),
            'second_source' => $goal->second_source,
            'second_source_ref' => $goal->second_source_ref,
            'second_retrieved_at' => $goal->second_retrieved_at?->format('Y-m-d'),
            'confirmation' => $goal->confirmation,
        ];
    }

    /**
     * What replaceShootouts() compares two shootouts on: every column but the id.
     *
     * @param  ShootoutRow  $row
     */
    public static function shootoutKey(array $row): string
    {
        return self::key([
            $row['match_id'], $row['winner_team_id'], $row['winner_team_kind'], $row['first_shooter_team_id'] ?? null,
            $row['first_shooter_team_kind'] ?? null, ...self::provenanceParts($row),
        ]);
    }

    /**
     * A stored shootout as a replaceShootouts() row.
     *
     * @return ShootoutRow
     */
    public static function shootoutRow(Shootout $shootout): array
    {
        return [
            'match_id' => $shootout->match_id,
            'winner_team_id' => $shootout->winner_team_id,
            'winner_team_kind' => $shootout->winner_team_kind,
            'first_shooter_team_id' => $shootout->first_shooter_team_id,
            'first_shooter_team_kind' => $shootout->first_shooter_team_kind,
            'source' => $shootout->source,
            'source_ref' => $shootout->source_ref,
            'retrieved_at' => $shootout->retrieved_at->format('Y-m-d'),
            'second_source' => $shootout->second_source,
            'second_source_ref' => $shootout->second_source_ref,
            'second_retrieved_at' => $shootout->second_retrieved_at?->format('Y-m-d'),
            'confirmation' => $shootout->confirmation,
        ];
    }

    /**
     * What replaceTeamNames() compares two names of one team on: every column but the id and the team.
     *
     * @param  TeamNameRow  $row
     */
    public static function teamNameKey(array $row): string
    {
        return self::key([
            $row['name'], $row['valid_from_on'] ?? null, $row['valid_from_year'] ?? null, $row['valid_from_month'] ?? null,
            $row['valid_from_precision'] ?? null, $row['valid_to_on'] ?? null, $row['valid_to_year'] ?? null,
            $row['valid_to_month'] ?? null, $row['valid_to_precision'] ?? null, ...self::provenanceParts($row),
        ]);
    }

    /**
     * A stored team name as a replaceTeamNames() row.
     *
     * @return TeamNameRow
     */
    public static function teamNameRow(TeamName $name): array
    {
        return [
            'name' => $name->name,
            'valid_from_on' => $name->valid_from_on?->format('Y-m-d'),
            'valid_from_year' => $name->valid_from_year,
            'valid_from_month' => $name->valid_from_month,
            'valid_from_precision' => $name->valid_from_precision,
            'valid_to_on' => $name->valid_to_on?->format('Y-m-d'),
            'valid_to_year' => $name->valid_to_year,
            'valid_to_month' => $name->valid_to_month,
            'valid_to_precision' => $name->valid_to_precision,
            'source' => $name->source,
            'source_ref' => $name->source_ref,
            'retrieved_at' => $name->retrieved_at->format('Y-m-d'),
            'second_source' => $name->second_source,
            'second_source_ref' => $name->second_source_ref,
            'second_retrieved_at' => $name->second_retrieved_at?->format('Y-m-d'),
            'confirmation' => $name->confirmation,
        ];
    }

    /**
     * What replaceEditionTeams() compares two rows of one edition on: every column but the id and the edition.
     *
     * @param  EditionTeamRow  $row
     */
    public static function editionTeamKey(array $row): string
    {
        return self::key([
            $row['team_id'], $row['team_kind'], $row['position'] ?? null, $row['stage'] ?? null, $row['played'] ?? null,
            $row['won'] ?? null, $row['drawn'] ?? null, $row['lost'] ?? null, $row['goals_for'] ?? null,
            $row['goals_against'] ?? null, $row['points'] ?? null, ...self::provenanceParts($row),
        ]);
    }

    /**
     * A stored edition team as a replaceEditionTeams() row.
     *
     * @return EditionTeamRow
     */
    public static function editionTeamRow(EditionTeam $team): array
    {
        return [
            'team_id' => $team->team_id,
            'team_kind' => $team->team_kind,
            'position' => $team->position,
            'stage' => $team->stage,
            'played' => $team->played,
            'won' => $team->won,
            'drawn' => $team->drawn,
            'lost' => $team->lost,
            'goals_for' => $team->goals_for,
            'goals_against' => $team->goals_against,
            'points' => $team->points,
            ...self::provenanceOf($team),
        ];
    }

    /**
     * What replaceSquads() compares two rows of one edition on: every column but the id and the edition.
     *
     * @param  SquadRow  $row
     */
    public static function squadKey(array $row): string
    {
        return self::key([$row['team_id'], $row['team_kind'], $row['person_id'], $row['shirt_number'] ?? null, ...self::provenanceParts($row)]);
    }

    /**
     * A stored squad row as a replaceSquads() row.
     *
     * @return SquadRow
     */
    public static function squadRow(Squad $squad): array
    {
        return [
            'team_id' => $squad->team_id,
            'team_kind' => $squad->team_kind,
            'person_id' => $squad->person_id,
            'shirt_number' => $squad->shirt_number,
            ...self::provenanceOf($squad),
        ];
    }

    /**
     * What replaceHonours() compares two rows of one edition on: every column but the id and the edition.
     *
     * @param  HonourRow  $row
     */
    public static function honourKey(array $row): string
    {
        return self::key([$row['winner_id'], ...self::provenanceParts($row)]);
    }

    /**
     * A stored honour as a replaceHonours() row.
     *
     * @return HonourRow
     */
    public static function honourRow(Honour $honour): array
    {
        return ['winner_id' => $honour->winner_id, ...self::provenanceOf($honour)];
    }

    /**
     * @param  array<string, mixed>  $attributes  child-table columns
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     *
     * @throws InvalidArgumentException when the name or an alias is too long after TextNormalizer::norm()
     */
    public function create(EntityKind $kind, string $name, array $attributes = [], array $aliases = []): Entity
    {
        self::assertNormFits($name, $aliases);

        return $this->insert($kind, $name, $attributes, $aliases);
    }

    /**
     * The entity with this kind and name, created when missing. An existing one gets the given child columns
     * and any aliases it doesn't have yet.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     *
     * @throws InvalidArgumentException when the name or an alias is too long after TextNormalizer::norm()
     */
    public function findOrCreate(EntityKind $kind, string $name, array $attributes = [], array $aliases = []): Entity
    {
        self::assertNormFits($name, $aliases);

        return DB::transaction(function () use ($kind, $name, $attributes, $aliases) {
            $entity = Entity::query()->where('kind', $kind)->where('name', $name)->lockForUpdate()->first();
            if ($entity === null) {
                return $this->create($kind, $name, $attributes, $aliases);
            }

            $child = $this->childClass($kind)::query()->findOrFail($entity->id);
            $child->fill($attributes);
            if ($child->isDirty()) {
                $child->save();
            }
            $this->addAliases($entity, $aliases);

            return $entity;
        });
    }

    /**
     * The entity with this Wikidata QID, brought in line with the content pack: found by its QID first, else a
     * row of the same kind and name without a QID is adopted, else it is created. A new name renames the entity
     * and its one name alias. Aliases not given any more are deleted (never the name alias), missing ones are
     * added, and one whose norm() is already there takes the given spelling and type. Given child columns are
     * written to the child row (created when missing) when they differ; without any the child row is not touched.
     * An entity already in line is not written.
     *
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases  without the name alias
     * @param  array<string, mixed>  $attributes  child-table columns the pack sets (a competition's type)
     * @param  int|null  $sitelinks  entities.sitelinks, given by the catalogue sync; null leaves the stored count
     *
     * @throws InvalidArgumentException when the name or an alias is too long after TextNormalizer::norm()
     * @throws RuntimeException when the QID belongs to an entity of another kind
     */
    public function syncByQid(EntityKind $kind, string $qid, string $name, array $aliases, array $attributes = [], ?int $sitelinks = null): Entity
    {
        self::assertNormFits($name, $aliases, $qid);

        return DB::transaction(function () use ($kind, $qid, $name, $aliases, $attributes, $sitelinks) {
            $entity = Entity::query()->where('wikidata_qid', $qid)->lockForUpdate()->first();
            if ($entity !== null && $entity->kind !== $kind) {
                throw new RuntimeException("$qid is a {$entity->kind->value}, not a {$kind->value}.");
            }
            $entity ??= Entity::query()->where('kind', $kind)->where('name', $name)->whereNull('wikidata_qid')
                ->orderBy('id')->lockForUpdate()->first();
            if ($entity === null) {
                return $this->insert($kind, $name, $attributes, $aliases, $qid, $sitelinks);
            }

            $entity->fill(['wikidata_qid' => $qid, 'name' => $name, ...self::sitelinksColumn($sitelinks)]);
            if ($entity->isDirty()) {
                $entity->save();
            }
            if ($attributes !== []) {
                $this->syncChild($kind, $entity, $attributes);
            }
            $this->syncAliases($entity, $name, $aliases);

            return $entity;
        });
    }

    /**
     * The entity with this Wikidata QID, brought in line with the catalogue snapshot (catalogue:sync): found by its
     * QID only (a row without a QID is never adopted by its name), else created with the QID, the child columns and
     * only its name alias. An existing one gets the given child columns (its child row is created when missing);
     * with $keepName false a new name renames
     * the entity and its name alias (another alias with the new name's norm() is deleted first). With $keepName
     * true (an entity of the content pack, which owns names and aliases) the name and aliases are never touched.
     * Other aliases are never touched either. A given sitelink count is written to entities.sitelinks whatever
     * $keepName is. An entity already in line is not written.
     *
     * @param  array<string, mixed>  $attributes  child-table columns
     * @param  int|null  $sitelinks  the entity's Wikidata sitelink count; null leaves the stored one
     *
     * @throws InvalidArgumentException when the name has no letter or digit left after TextNormalizer::norm(), or
     *                                  more than CatalogueSnapshot::NAME_NORM_MAX
     * @throws RuntimeException when the QID belongs to an entity of another kind
     */
    public function syncCatalogue(EntityKind $kind, string $qid, string $name, array $attributes, bool $keepName, ?int $sitelinks = null): Entity
    {
        // The name alias needs an alias_norm of 1 to NAME_NORM_MAX characters; CatalogueSnapshot refuses such a
        // name first. Checked before any write: strict MySQL would only reject the alias write ("Data too long").
        if (TextNormalizer::norm($name) === '') {
            throw new InvalidArgumentException("$qid: the name \"$name\" has no letter or digit left after TextNormalizer::norm().");
        }
        self::assertNormFits($name, [], $qid);

        return DB::transaction(function () use ($kind, $qid, $name, $attributes, $keepName, $sitelinks) {
            $entity = Entity::query()->where('wikidata_qid', $qid)->lockForUpdate()->first();
            if ($entity === null) {
                return $this->insert($kind, $name, $attributes, [], $qid, $sitelinks);
            }
            if ($entity->kind !== $kind) {
                throw new RuntimeException("$qid is a {$entity->kind->value}, not a {$kind->value}.");
            }

            $this->syncChild($kind, $entity, $attributes);
            $entity->fill(self::sitelinksColumn($sitelinks));
            if ($entity->isDirty()) {
                $entity->save();
            }
            if (! $keepName && $entity->name !== $name) {
                $this->rename($entity, $name);
            }

            return $entity;
        });
    }

    /**
     * Makes the person's player spells exactly $rows, compared as a multiset on spellKey(): matching rows stay,
     * the others are deleted, the missing ones inserted (fee_eur never set). Coach spells are never touched.
     *
     * @param  list<SpellRow>  $rows
     * @return array{created: int, deleted: int}
     */
    public function replaceSpells(int $personId, array $rows): array
    {
        return DB::transaction(fn () => $this->replaceMultiset(
            Spell::query()->where('person_id', $personId)->where('role', SpellRole::Player),
            $rows,
            self::spellKey(...),
            self::spellRow(...),
            fn (array $row) => ['person_id' => $personId, 'role' => SpellRole::Player->value, ...self::spellColumns($row)],
        ));
    }

    /**
     * Makes the club's home stadium rows exactly $rows, compared as a multiset on clubStadiumKey() like
     * replaceSpells().
     *
     * @param  list<ClubStadiumRow>  $rows
     * @return array{created: int, deleted: int}
     */
    public function replaceClubStadiums(int $clubId, array $rows): array
    {
        return DB::transaction(fn () => $this->replaceMultiset(
            ClubStadium::query()->where('club_id', $clubId),
            $rows,
            self::clubStadiumKey(...),
            self::clubStadiumRow(...),
            fn (array $row) => [
                'club_id' => $clubId, 'stadium_id' => $row['stadium_id'], 'from_year' => $row['from_year'], 'to_year' => $row['to_year'],
                ...self::provenanceColumns($row),
            ],
        ));
    }

    /**
     * Makes the matches played from $from to $to (Y-m-d, both included) exactly $rows. A match is the same match
     * when played_on, home_team_id and away_team_id are the same: it is updated in place when another column differs
     * (its goals and shootout stay), inserted when missing and deleted, with its goals and shootout, when not in
     * $rows. A match that is the same in every column is not written. With $sources, only the matches one of whose two
     * sources (source, second_source) is in the list are deleted: a match no listed source gives is left alone unless a
     * row of $rows is the same match (same played_on and teams); that stored match is then adopted: updated in place
     * with the row's columns, so its source, second_source and confirmation are the row's (a row that has no
     * second source leaves the stored match with one source), and its goals and shootout stay.
     *
     * @param  list<MatchRow>  $rows  each played_on within $from and $to, each match once
     * @param  list<FactSource>|null  $sources
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws InvalidArgumentException when a row is outside the dates or two rows are the same match (nothing written)
     */
    public function replaceMatches(array $rows, string $from, string $to, ?array $sources = null): array
    {
        foreach ($rows as $row) {
            if ($row['played_on'] < $from || $row['played_on'] > $to) {
                throw new InvalidArgumentException("The match on {$row['played_on']} is outside $from to $to.");
            }
        }

        // Every stored match of the range takes part in identity matching, so a wanted row never collides with a match
        // of a source outside $sources (matches_played_on_home_away_unique); only the matches of $sources are deleted.
        $listed = $sources === null ? null : array_map(fn (FactSource $source) => $source->value, $sources);

        return DB::transaction(fn () => $this->replaceKeyed(
            FootballMatch::query()->whereBetween('played_on', [$from, $to]),
            $rows,
            'match',
            fn (array $row) => "{$row['played_on']}|{$row['home_team_id']}|{$row['away_team_id']}",
            self::matchKey(...),
            self::matchRow(...),
            self::matchColumns(...),
            deletable: $listed === null ? null : fn (FootballMatch $match) => in_array($match->source->value, $listed, true)
                || in_array($match->second_source?->value, $listed, true),
        ));
    }

    /**
     * Makes the match's goals exactly $rows, compared as a multiset on goalKey() like replaceSpells(): a changed
     * goal is deleted and created again.
     *
     * @param  list<GoalRow>  $rows
     * @return array{created: int, deleted: int}
     */
    public function replaceGoals(int $matchId, array $rows): array
    {
        return DB::transaction(fn () => $this->replaceMultiset(
            Goal::query()->where('match_id', $matchId),
            $rows,
            self::goalKey(...),
            self::goalRow(...),
            fn (array $row) => ['match_id' => $matchId, ...self::goalColumns($row)],
        ));
    }

    /**
     * Makes the shootouts of the matches $matchIds exactly $rows (one per match, by match_id): updated in place when a
     * column differs, inserted when missing, deleted when its match is in $matchIds and has no row.
     *
     * @param  list<int>  $matchIds
     * @param  list<ShootoutRow>  $rows  each match_id in $matchIds, each match once
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws InvalidArgumentException when a row's match is not in $matchIds or a match has two rows (nothing written)
     */
    public function replaceShootouts(array $matchIds, array $rows): array
    {
        foreach ($rows as $row) {
            if (! in_array($row['match_id'], $matchIds, true)) {
                throw new InvalidArgumentException("The shootout of match {$row['match_id']} is not for one of the given matches.");
            }
        }

        return DB::transaction(fn () => $this->replaceKeyed(
            Shootout::query()->whereIn('match_id', $matchIds),
            $rows,
            'shootout',
            fn (array $row) => (string) $row['match_id'],
            self::shootoutKey(...),
            self::shootoutRow(...),
            self::shootoutColumns(...),
        ));
    }

    /**
     * Makes the names of one team exactly $rows. A name is the same name when its text and range (the year, month and
     * day of both ends, as team_names.range_key) are the same: it is updated in place when another column differs,
     * inserted when missing and deleted when not in $rows.
     *
     * @param  list<TeamNameRow>  $rows  each name and range once
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws InvalidArgumentException when two rows are the same name and range (nothing written)
     */
    public function replaceTeamNames(int $teamId, EntityKind $teamKind, array $rows): array
    {
        return DB::transaction(fn () => $this->replaceKeyed(
            TeamName::query()->where('team_id', $teamId),
            $rows,
            'team name',
            fn (array $row) => self::key([
                $row['name'], $row['valid_from_year'] ?? null, $row['valid_from_month'] ?? null, self::dayOf($row['valid_from_on'] ?? null),
                $row['valid_to_year'] ?? null, $row['valid_to_month'] ?? null, self::dayOf($row['valid_to_on'] ?? null),
            ]),
            self::teamNameKey(...),
            self::teamNameRow(...),
            fn (array $row) => [
                'team_id' => $teamId, 'team_kind' => $teamKind->value, 'name' => $row['name'],
                'valid_from_on' => $row['valid_from_on'] ?? null, 'valid_from_year' => $row['valid_from_year'] ?? null,
                'valid_from_month' => $row['valid_from_month'] ?? null, 'valid_from_precision' => self::scalar($row['valid_from_precision'] ?? null),
                'valid_to_on' => $row['valid_to_on'] ?? null, 'valid_to_year' => $row['valid_to_year'] ?? null,
                'valid_to_month' => $row['valid_to_month'] ?? null, 'valid_to_precision' => self::scalar($row['valid_to_precision'] ?? null),
                ...self::provenanceColumns($row),
            ],
        ));
    }

    /**
     * Makes the teams of the edition exactly $rows, by team: updated in place when a column differs, inserted when
     * missing, deleted when not in $rows. A deleted team takes its squad rows (squads references edition_teams) with it.
     *
     * @param  list<EditionTeamRow>  $rows  each team once
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws InvalidArgumentException when a team has two rows (nothing written)
     */
    public function replaceEditionTeams(int $editionId, array $rows): array
    {
        return DB::transaction(fn () => $this->replaceKeyed(
            EditionTeam::query()->where('edition_id', $editionId),
            $rows,
            'edition team',
            fn (array $row) => (string) $row['team_id'],
            self::editionTeamKey(...),
            self::editionTeamRow(...),
            fn (array $row) => [
                'edition_id' => $editionId, 'team_id' => $row['team_id'], 'team_kind' => $row['team_kind']->value,
                'position' => $row['position'] ?? null, 'stage' => self::scalar($row['stage'] ?? null), 'played' => $row['played'] ?? null,
                'won' => $row['won'] ?? null, 'drawn' => $row['drawn'] ?? null, 'lost' => $row['lost'] ?? null,
                'goals_for' => $row['goals_for'] ?? null, 'goals_against' => $row['goals_against'] ?? null, 'points' => $row['points'] ?? null,
                ...self::provenanceColumns($row),
            ],
            function (array $ids) use ($editionId): void {
                $teamIds = EditionTeam::query()->whereKey($ids)->pluck('team_id')->all();
                Squad::query()->where('edition_id', $editionId)->whereIn('team_id', $teamIds)->delete();
            },
        ));
    }

    /**
     * Makes the squads of the edition exactly $rows, by team and person: updated in place when a column differs,
     * inserted when missing, deleted when not in $rows. Each team must be one of the edition's teams (replaceEditionTeams()).
     *
     * @param  list<SquadRow>  $rows  each team and person once
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws InvalidArgumentException when a person has two rows in a team (nothing written)
     */
    public function replaceSquads(int $editionId, array $rows): array
    {
        return DB::transaction(fn () => $this->replaceKeyed(
            Squad::query()->where('edition_id', $editionId),
            $rows,
            'squad member',
            fn (array $row) => "{$row['team_id']}|{$row['person_id']}",
            self::squadKey(...),
            self::squadRow(...),
            fn (array $row) => [
                'edition_id' => $editionId, 'team_id' => $row['team_id'], 'team_kind' => $row['team_kind']->value,
                'person_id' => $row['person_id'], 'shirt_number' => $row['shirt_number'] ?? null, ...self::provenanceColumns($row),
            ],
        ));
    }

    /**
     * Makes the honours of the edition exactly $rows, by winner: updated in place when a column differs, inserted
     * when missing, deleted when not in $rows.
     *
     * @param  list<HonourRow>  $rows  each winner once
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws InvalidArgumentException when a winner has two rows (nothing written)
     */
    public function replaceHonours(int $editionId, array $rows): array
    {
        return DB::transaction(fn () => $this->replaceKeyed(
            Honour::query()->where('edition_id', $editionId),
            $rows,
            'honour',
            fn (array $row) => (string) $row['winner_id'],
            self::honourKey(...),
            self::honourRow(...),
            fn (array $row) => ['edition_id' => $editionId, 'winner_id' => $row['winner_id'], ...self::provenanceColumns($row)],
        ));
    }

    /** Clears the nation's fifa_code (unique), so catalogue:sync can give the code to another nation. */
    public function clearFifaCode(int $nationId): void
    {
        Nation::query()->whereKey($nationId)->update(['fifa_code' => null]);
    }

    /**
     * @param  SpellRow  $row
     * @return array<string, mixed>
     */
    private static function spellColumns(array $row): array
    {
        return [
            'team_id' => $row['team_id'],
            'team_kind' => $row['team_kind']->value,
            'started_on' => $row['started_on'],
            'ended_on' => $row['ended_on'],
            'started_year' => $row['started_year'],
            'ended_year' => $row['ended_year'],
            'is_loan' => $row['is_loan'],
            'started_month' => $row['started_month'] ?? null,
            'started_precision' => self::scalar($row['started_precision'] ?? null),
            'ended_month' => $row['ended_month'] ?? null,
            'ended_precision' => self::scalar($row['ended_precision'] ?? null),
            'league_apps' => $row['league_apps'] ?? null,
            'league_goals' => $row['league_goals'] ?? null,
            ...self::provenanceColumns($row),
        ];
    }

    /**
     * @param  MatchRow  $row
     * @return array<string, mixed>
     */
    private static function matchColumns(array $row): array
    {
        return [
            'edition_id' => $row['edition_id'] ?? null,
            'tournament' => $row['tournament'] ?? null,
            'round' => $row['round'] ?? null,
            'played_on' => $row['played_on'],
            'home_team_id' => $row['home_team_id'],
            'home_team_kind' => $row['home_team_kind']->value,
            'away_team_id' => $row['away_team_id'],
            'away_team_kind' => $row['away_team_kind']->value,
            'home_score' => $row['home_score'],
            'away_score' => $row['away_score'],
            'home_ht' => $row['home_ht'] ?? null,
            'away_ht' => $row['away_ht'] ?? null,
            'home_et' => $row['home_et'] ?? null,
            'away_et' => $row['away_et'] ?? null,
            'home_pens' => $row['home_pens'] ?? null,
            'away_pens' => $row['away_pens'] ?? null,
            'neutral' => $row['neutral'] ?? null,
            'city' => $row['city'] ?? null,
            'country' => $row['country'] ?? null,
            ...self::provenanceColumns($row),
        ];
    }

    /**
     * @param  GoalRow  $row
     * @return array<string, mixed>
     */
    private static function goalColumns(array $row): array
    {
        return [
            'team_id' => $row['team_id'],
            'team_kind' => $row['team_kind']->value,
            'person_id' => $row['person_id'] ?? null,
            'scorer_name' => $row['scorer_name'],
            'minute' => $row['minute'] ?? null,
            'stoppage' => $row['stoppage'] ?? null,
            'penalty' => $row['penalty'] ?? false,
            'own_goal' => $row['own_goal'] ?? false,
            ...self::provenanceColumns($row),
        ];
    }

    /**
     * @param  ShootoutRow  $row
     * @return array<string, mixed>
     */
    private static function shootoutColumns(array $row): array
    {
        return [
            'match_id' => $row['match_id'],
            'winner_team_id' => $row['winner_team_id'],
            'winner_team_kind' => $row['winner_team_kind']->value,
            'first_shooter_team_id' => $row['first_shooter_team_id'] ?? null,
            'first_shooter_team_kind' => self::scalar($row['first_shooter_team_kind'] ?? null),
            ...self::provenanceColumns($row),
        ];
    }

    /**
     * The seven provenance columns of a row, enums as their values.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function provenanceColumns(array $row): array
    {
        return [
            'source' => self::scalar($row['source'] ?? null),
            'source_ref' => $row['source_ref'] ?? null,
            'retrieved_at' => $row['retrieved_at'] ?? null,
            'second_source' => self::scalar($row['second_source'] ?? null),
            'second_source_ref' => $row['second_source_ref'] ?? null,
            'second_retrieved_at' => $row['second_retrieved_at'] ?? null,
            'confirmation' => self::scalar($row['confirmation'] ?? null),
        ];
    }

    /**
     * The provenance of a row in key order, for the *Key() methods.
     *
     * @param  array<string, mixed>  $row
     * @return list<mixed>
     */
    private static function provenanceParts(array $row): array
    {
        return array_values(self::provenanceColumns($row));
    }

    /**
     * The provenance of a stored row as the keys of a row.
     *
     * @return ProvenanceRow
     */
    private static function provenanceOf(Model $model): array
    {
        $date = fn (string $attribute): ?string => ($value = $model->getAttribute($attribute)) instanceof CarbonInterface ? $value->format('Y-m-d') : null;
        $source = fn (string $attribute): ?FactSource => ($value = $model->getAttribute($attribute)) instanceof FactSource ? $value : null;
        $confirmation = $model->getAttribute('confirmation');
        $sourceRef = $model->getAttribute('source_ref');
        $secondSourceRef = $model->getAttribute('second_source_ref');

        return [
            'source' => $source('source'),
            'source_ref' => is_string($sourceRef) ? $sourceRef : null,
            'retrieved_at' => $date('retrieved_at'),
            'second_source' => $source('second_source'),
            'second_source_ref' => is_string($secondSourceRef) ? $secondSourceRef : null,
            'second_retrieved_at' => $date('second_retrieved_at'),
            'confirmation' => $confirmation instanceof Confirmation ? $confirmation : null,
        ];
    }

    /** An enum as its value, anything else as it is. */
    private static function scalar(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /** The day of a Y-m-d date, null without one. */
    private static function dayOf(?string $date): ?int
    {
        return $date === null ? null : (int) mb_substr($date, 8, 2);
    }

    /**
     * The compared form of a row's parts: enums as their values, booleans as 0 and 1.
     *
     * @param  list<mixed>  $parts
     */
    private static function key(array $parts): string
    {
        return json_encode(
            array_map(fn (mixed $part) => is_bool($part) ? (int) $part : self::scalar($part), $parts),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Refuses a name or alias whose TextNormalizer::norm() is longer than CatalogueSnapshot::NAME_NORM_MAX, the
     * length of entity_aliases.alias_norm: norm() can lengthen a text (ß to ss, æ to ae, љ to lj), and strict MySQL
     * would only reject the alias write ("Data too long"). Called before any write.
     *
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     *
     * @throws InvalidArgumentException
     */
    private static function assertNormFits(string $name, array $aliases, ?string $qid = null): void
    {
        $prefix = $qid === null ? '' : "$qid: ";
        $texts = ["the name \"$name\"" => $name];
        foreach ($aliases as $alias) {
            $text = is_string($alias) ? $alias : $alias['alias'];
            $texts["the alias \"$text\" of \"$name\""] = $text;
        }
        foreach ($texts as $what => $text) {
            $length = mb_strlen(TextNormalizer::norm($text));
            if ($length > CatalogueSnapshot::NAME_NORM_MAX) {
                throw new InvalidArgumentException("$prefix$what is $length characters long after TextNormalizer::norm(), more than ".CatalogueSnapshot::NAME_NORM_MAX.' (entity_aliases.alias_norm).');
            }
        }
    }

    /**
     * The entities.sitelinks column of a write: nothing when no count is given, so the stored one stays.
     *
     * @return array{sitelinks?: int}
     */
    private static function sitelinksColumn(?int $sitelinks): array
    {
        return $sitelinks === null ? [] : ['sitelinks' => $sitelinks];
    }

    /**
     * Makes the rows of $stored exactly $rows, compared as a multiset on $key: matching rows stay, the others are
     * deleted, the missing ones inserted. Runs in the caller's transaction.
     *
     * @template TModel of Model
     * @template TRow of array<string, mixed>
     *
     * @param  Builder<TModel>  $stored  the rows in the replace's scope
     * @param  list<TRow>  $rows
     * @param  Closure(TRow): string  $key
     * @param  Closure(TModel): TRow  $toRow  a stored row as a row
     * @param  Closure(TRow): array<string, mixed>  $columns  the columns of a new row, without the timestamps
     * @return array{created: int, deleted: int}
     */
    private function replaceMultiset(Builder $stored, array $rows, Closure $key, Closure $toRow, Closure $columns): array
    {
        $ids = [];
        foreach ($stored->orderBy('id')->lockForUpdate()->get() as $model) {
            $ids[$key($toRow($model))][] = $model->getKey();
        }

        $missing = [];
        foreach ($rows as $row) {
            $rowKey = $key($row);
            if (($ids[$rowKey] ?? []) !== []) {
                array_shift($ids[$rowKey]);
            } else {
                $missing[] = $row;
            }
        }

        $deleted = array_merge([], ...array_values($ids));
        if ($deleted !== []) {
            $stored->getModel()->newQuery()->whereKey($deleted)->delete();
        }
        $this->insertRows($stored->getModel(), array_map($columns, $missing));

        return ['created' => count($missing), 'deleted' => count($deleted)];
    }

    /**
     * Makes the rows of $stored exactly $rows, where $identity names the same row in both: a stored row that is not
     * in $rows is deleted, one whose $key differs from its row is updated in place, a row without a stored one is
     * inserted. Runs in the caller's transaction.
     *
     * @template TModel of Model
     * @template TRow of array<string, mixed>
     *
     * @param  Builder<TModel>  $stored  the rows in the replace's scope
     * @param  list<TRow>  $rows
     * @param  Closure(TRow): string  $identity
     * @param  Closure(TRow): string  $key
     * @param  Closure(TModel): TRow  $toRow  a stored row as a row
     * @param  Closure(TRow): array<string, mixed>  $columns  the columns of a row, without the timestamps
     * @param  (Closure(list<int|string>): void)|null  $beforeDelete  called with the ids about to be deleted
     * @param  (Closure(TModel): bool)|null  $deletable  false for a stored row that must stay when no row is the same (null: every stored row may go)
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws InvalidArgumentException when two rows have the same identity
     */
    private function replaceKeyed(Builder $stored, array $rows, string $what, Closure $identity, Closure $key, Closure $toRow, Closure $columns, ?Closure $beforeDelete = null, ?Closure $deletable = null): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $id = $identity($row);
            if (isset($wanted["k$id"])) {
                throw new InvalidArgumentException("The $what $id is in the rows twice.");
            }
            $wanted["k$id"] = $row;
        }

        $deleted = [];
        $updated = 0;
        $now = now();
        $updates = [];
        foreach ($stored->orderBy('id')->lockForUpdate()->get() as $model) {
            $current = $toRow($model);
            $id = "k{$identity($current)}";
            if (! isset($wanted[$id])) {
                if ($deletable === null || $deletable($model)) {
                    $deleted[] = $model->getKey();
                }
            } else {
                if ($key($wanted[$id]) !== $key($current)) {
                    $updates[] = [$model->getKey(), $columns($wanted[$id])];
                }
                unset($wanted[$id]);
            }
        }

        if ($deleted !== []) {
            if ($beforeDelete !== null) {
                $beforeDelete($deleted);
            }
            $stored->getModel()->newQuery()->whereKey($deleted)->delete();
        }
        foreach ($updates as [$modelId, $values]) {
            $stored->getModel()->newQuery()->whereKey($modelId)->update([...$values, 'updated_at' => $now]);
            $updated++;
        }
        $this->insertRows($stored->getModel(), array_map($columns, array_values($wanted)));

        return ['created' => count($wanted), 'updated' => $updated, 'deleted' => count($deleted)];
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the columns of new rows, all with the same keys
     */
    private function insertRows(Model $model, array $rows): void
    {
        $now = now();
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $model->newQuery()->insert(array_map(fn (array $row) => [...$row, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
    }

    /**
     * Renames the entity and its name alias; another alias with the new name's norm() is deleted first, so
     * (entity_id, alias_norm) stays unique. The caller has checked that norm() is not empty.
     */
    private function rename(Entity $entity, string $name): void
    {
        $entity->update(['name' => $name]);

        $norm = TextNormalizer::norm($name);
        $nameAlias = null;
        foreach ($entity->aliases()->orderBy('id')->lockForUpdate()->get() as $row) {
            if ($row->type === AliasType::Name && $nameAlias === null) {
                $nameAlias = $row;
            } elseif ($row->alias_norm === $norm) {
                $row->delete();
            }
        }

        if ($nameAlias === null) {
            EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => $name, 'alias_norm' => $norm, 'type' => AliasType::Name]);
        } else {
            $nameAlias->update(['alias' => $name, 'alias_norm' => $norm]);
        }
    }

    /**
     * Gives the entity's child row the columns in $attributes, creating the row when it is missing; an unchanged
     * row is not written.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function syncChild(EntityKind $kind, Entity $entity, array $attributes): void
    {
        $child = $this->childClass($kind)::query()->lockForUpdate()->find($entity->id);
        if ($child === null) {
            $this->childClass($kind)::query()->create(['entity_id' => $entity->id, ...$attributes]);
        } else {
            $child->fill($attributes);
            if ($child->isDirty()) {
                $child->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     */
    private function insert(EntityKind $kind, string $name, array $attributes, array $aliases, ?string $qid = null, ?int $sitelinks = null): Entity
    {
        return DB::transaction(function () use ($kind, $name, $attributes, $aliases, $qid, $sitelinks) {
            $entity = Entity::query()->create(['kind' => $kind, 'name' => $name, 'wikidata_qid' => $qid, ...self::sitelinksColumn($sitelinks)]);
            $this->childClass($kind)::query()->create(['entity_id' => $entity->id, ...$attributes]);
            $this->addAliases($entity, [['alias' => $name, 'type' => AliasType::Name], ...$aliases], []);

            return $entity;
        });
    }

    /**
     * Makes the entity's aliases exactly its name alias plus $aliases (see syncByQid()).
     *
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     */
    private function syncAliases(Entity $entity, string $name, array $aliases): void
    {
        $nameNorm = TextNormalizer::norm($name);
        $wanted = [];
        foreach ($aliases as $alias) {
            $alias = is_string($alias) ? ['alias' => $alias, 'type' => AliasType::Nickname] : $alias;
            $norm = TextNormalizer::norm($alias['alias']);
            if ($norm !== '' && $norm !== $nameNorm) {
                $wanted[$norm] ??= $alias;
            }
        }

        $nameAlias = null;
        foreach ($entity->aliases()->orderBy('id')->lockForUpdate()->get() as $row) {
            if ($row->type === AliasType::Name && $nameAlias === null) {
                $nameAlias = $row;

                continue;
            }
            // A second name alias, the new name as another type (it becomes the name alias), or one not given.
            if ($row->type === AliasType::Name || $row->alias_norm === $nameNorm || ! isset($wanted[$row->alias_norm])) {
                $row->delete();

                continue;
            }
            $row->fill($wanted[$row->alias_norm]);
            if ($row->isDirty()) {
                $row->save();
            }
            unset($wanted[$row->alias_norm]);
        }

        if ($nameAlias === null) {
            EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => $name, 'alias_norm' => $nameNorm, 'type' => AliasType::Name]);
        } else {
            $nameAlias->fill(['alias' => $name, 'alias_norm' => $nameNorm]);
            if ($nameAlias->isDirty()) {
                $nameAlias->save();
            }
        }

        $this->addAliases($entity, array_values($wanted));
    }

    /**
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     * @param  list<string>|null  $known  the entity's alias norms when the caller knows them (a new entity: none)
     */
    private function addAliases(Entity $entity, array $aliases, ?array $known = null): void
    {
        $known ??= $entity->aliases()->pluck('alias_norm')->all();
        foreach ($aliases as $alias) {
            ['alias' => $text, 'type' => $type] = is_string($alias) ? ['alias' => $alias, 'type' => AliasType::Nickname] : $alias;
            $norm = TextNormalizer::norm($text);
            if ($norm === '' || in_array($norm, $known, true)) {
                continue;
            }
            EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => $text, 'alias_norm' => $norm, 'type' => $type]);
            $known[] = $norm;
        }
    }

    /**
     * @return class-string<Model>
     */
    private function childClass(EntityKind $kind): string
    {
        return match ($kind) {
            EntityKind::Person => Person::class,
            EntityKind::Club => Club::class,
            EntityKind::Nation => Nation::class,
            EntityKind::Stadium => Stadium::class,
            EntityKind::Competition => Competition::class,
            EntityKind::Edition => Edition::class,
            EntityKind::NationalTeam => NationalTeam::class,
        };
    }
}
