<?php

namespace App\Content\Generation\Associations;

use App\Catalogue\JsonLines;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Support\TextNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Everything content:generate-associations reads from the database, loaded once and read only: the entities at or
 * above the popularity threshold with their aliases and catalogue columns, and the fact rows between two such
 * entities, never a `conflicting` one. The popularity of an entity is its Wikidata sitelink count from
 * `sitelinks.jsonl` of the snapshot directory (written by catalogue:fetch, not loaded by catalogue:sync); an entity the
 * file lacks counts 0, so it is below any threshold. It also names them: what an entity is shown as and what else it is
 * called.
 *
 * Nothing depends on the order the database answers in or on a row id, so the same facts give the same puzzles.
 *
 * @phpstan-type EntityRow array{kind: EntityKind, qid: string, number: int, name: string, sitelinks: int}
 * @phpstan-type PersonRow array{born_year: int|null, nation_id: int|null, position: string|null}
 * @phpstan-type ClubRow array{nation_id: int|null, city: string|null, founded_year: int|null}
 * @phpstan-type StadiumRow array{nation_id: int|null, city: string|null, capacity: int|null, opened_year: int|null}
 * @phpstan-type NationRow array{confederation: string|null, fifa_code: string|null}
 * @phpstan-type EditionRow array{competition_id: int, year: int}
 * @phpstan-type SpellFact array{person: int, team: int, loan: bool, apps: int|null, year: int|null, ref: string|null, retrieved: string|null}
 * @phpstan-type SquadFact array{edition: int, team: int, person: int, shirt: int|null, ref: string|null, retrieved: string|null}
 * @phpstan-type HonourFact array{competition: int, edition: int, year: int, winner: int, ref: string|null, retrieved: string|null}
 * @phpstan-type StadiumFact array{club: int, stadium: int, from: int|null, to: int|null, ref: string|null, retrieved: string|null}
 */
final class CatalogueFacts
{
    /** A men's national team name; the first group is what football calls the nation. */
    private const string NATIONAL_TEAM = '/^(.+?)(?: men[\'’]s)? national(?: association)? (?:football|soccer) team$/u';

    /** The start of a nation's formal name, dropped when football calls the nation by the rest ("Kingdom of the Netherlands"). */
    private const string FORMAL = '/^(?:Kingdom of the|Kingdom of|People[\'’]s Republic of|Republic of the|The) (.+)$/u';

    /** QIDs per entity lookup. */
    private const int CHUNK = 1000;

    /** @var array<int, EntityRow> the eligible entities by id */
    public array $entities = [];

    /** @var array<int, array<string, string>> entity id => alias_norm => alias, of the eligible entities */
    public array $aliases = [];

    /** @var array<int, PersonRow> */
    public array $people = [];

    /** @var array<int, ClubRow> */
    public array $clubs = [];

    /** @var array<int, StadiumRow> */
    public array $stadiums = [];

    /** @var array<int, NationRow> */
    public array $nations = [];

    /** @var array<int, int> eligible men's national teams: id => the id of their eligible nation */
    public array $nationalTeams = [];

    /** @var array<int, EditionRow> */
    public array $editions = [];

    /** @var list<SpellFact> player spells of eligible people at eligible clubs and national teams */
    public array $spells = [];

    /** @var list<SquadFact> */
    public array $squads = [];

    /** @var list<HonourFact> season winners among the eligible entities */
    public array $honours = [];

    /** @var list<StadiumFact> */
    public array $clubStadiums = [];

    /** @var array<int, int> eligible national teams of either gender whose nation is eligible: id => nation id */
    private array $teamNation = [];

    /** @var array<int, list<string>> nation id => the names its men's national teams give it, the best known team first */
    private array $footballNames = [];

    /** @var array<string, array<int, true>> alias_norm => the eligible entities that have it */
    private array $owners = [];

    /** @var array<string, int> sitelinks.jsonl: QID => Wikidata sitelink count */
    private array $counts = [];

    /**
     * @param  string  $snapshot  the snapshot directory the database was synced from; its sitelinks.jsonl gives the popularity
     *
     * @throws RuntimeException when the snapshot has no sitelinks.jsonl: without it no entity is popular
     */
    public static function load(int $minSitelinks, string $snapshot): self
    {
        $facts = new self;
        $facts->readSitelinks($snapshot);
        $facts->loadEntities($minSitelinks);
        $facts->loadColumns();
        $facts->loadFootballNames();
        $facts->loadFacts();

        return $facts;
    }

    public function has(?int $id): bool
    {
        return $id !== null && isset($this->entities[$id]);
    }

    public function kind(int $id): EntityKind
    {
        return $this->entities[$id]['kind'];
    }

    public function qid(int $id): string
    {
        return $this->entities[$id]['qid'];
    }

    public function sitelinks(int $id): int
    {
        return $this->entities[$id]['sitelinks'];
    }

    /**
     * Ordering of two eligible entities as answers: the better known one first, then the lower QID number.
     */
    public function compare(int $a, int $b): int
    {
        return [$this->entities[$b]['sitelinks'], $this->entities[$a]['number']] <=> [$this->entities[$a]['sitelinks'], $this->entities[$b]['number']];
    }

    /** @return list<string> the entity's aliases as written, by alias_norm */
    public function aliases(int $id): array
    {
        return array_values($this->aliases[$id] ?? []);
    }

    /** @return list<string> the entity's alias_norm values: what a column guess is matched against, with the extra aliases */
    public function aliasNorms(int $id): array
    {
        return array_map(strval(...), array_keys($this->aliases[$id] ?? []));
    }

    /**
     * Whether an eligible entity other than $own (and the others of $except) has this name or alias norm. A person's
     * alias takes nothing from a club, stadium or nation: nobody means the player who is nicknamed "Juventus" when the
     * answer is the club.
     *
     * @param  list<int>  $except
     */
    public function taken(string $norm, int $own, array $except = []): bool
    {
        $person = $this->kind($own) === EntityKind::Person;
        foreach ($this->owners[$norm] ?? [] as $id => $unused) {
            if ($id !== $own && ! in_array($id, $except, true) && ($person || $this->kind($id) !== EntityKind::Person)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a puzzle calls the entity: a person, competition or edition by its name, a club or stadium without its
     * generic words when it has that alias, a nation as football calls it and a national team by its nation.
     */
    public function shown(int $id): string
    {
        $name = $this->entities[$id]['name'];

        return match ($this->entities[$id]['kind']) {
            EntityKind::Club, EntityKind::Stadium => AnswerForms::display($name, $this->aliases($id)),
            EntityKind::Nation => $this->nationShown($id),
            EntityKind::NationalTeam => isset($this->teamNation[$id]) ? $this->nationShown($this->teamNation[$id]) : $name,
            default => $name,
        };
    }

    /**
     * The nation's name, or what its national team calls it when the name is only a formal form of that
     * ("Kingdom of the Netherlands" is shown as "Netherlands").
     */
    public function nationShown(int $nation): string
    {
        $name = $this->entities[$nation]['name'];
        if (preg_match(self::FORMAL, $name, $m) === 1 && in_array($m[1], $this->footballNames[$nation] ?? [], true)) {
            return $m[1];
        }

        return $name;
    }

    /**
     * Every name of a nation: its entity's name and aliases and what its men's national teams call it.
     *
     * @return list<string>
     */
    public function nationNames(int $nation): array
    {
        return array_values(array_unique([$this->entities[$nation]['name'], ...$this->aliases($nation), ...($this->footballNames[$nation] ?? [])]));
    }

    /** @return list<int> the eligible national teams of the nation */
    public function teamsOf(int $nation): array
    {
        return array_keys($this->teamNation, $nation, true);
    }

    /** The eligible nation of an eligible national team, null when it has none. */
    public function nationOfTeam(int $team): ?int
    {
        return $this->teamNation[$team] ?? null;
    }

    private function readSitelinks(string $snapshot): void
    {
        $path = mb_rtrim($snapshot, '/').'/sitelinks.jsonl';
        if (! is_file($path)) {
            throw new RuntimeException("{$path} is missing: the popularity of an entity comes from it (catalogue:fetch writes it).");
        }
        foreach (JsonLines::read($path) as $line) {
            $this->counts[(string) $line['qid']] = (int) $line['sitelinks'];
        }
    }

    private function loadEntities(int $minSitelinks): void
    {
        $popular = array_keys(array_filter($this->counts, fn (int $count) => $count >= $minSitelinks));
        foreach (array_chunk($popular, self::CHUNK) as $qids) {
            foreach (DB::table('entities')->whereIn('wikidata_qid', $qids)->get(['id', 'kind', 'name', 'wikidata_qid']) as $row) {
                $qid = (string) $row->wikidata_qid;
                $this->entities[(int) $row->id] = [
                    'kind' => EntityKind::from($row->kind), 'qid' => $qid,
                    'number' => (int) mb_substr($qid, 1), 'name' => (string) $row->name, 'sitelinks' => $this->counts[$qid],
                ];
            }
        }
        ksort($this->entities);

        $aliases = DB::table('entity_aliases')->whereIntegerInRaw('entity_id', array_keys($this->entities))
            ->select(['entity_id', 'alias', 'alias_norm'])->orderBy('id')->cursor();
        foreach ($aliases as $row) {
            $id = (int) $row->entity_id;
            $this->aliases[$id][(string) $row->alias_norm] = (string) $row->alias;
            $this->owners[(string) $row->alias_norm][$id] = true;
        }
        foreach (array_keys($this->aliases) as $id) {
            ksort($this->aliases[$id], SORT_STRING);
        }
    }

    private function loadColumns(): void
    {
        $int = fn (mixed $value) => $value === null ? null : (int) $value;
        // An entity a column points at counts only when it is eligible itself.
        $eligible = fn (mixed $id) => $id !== null && isset($this->entities[(int) $id]) ? (int) $id : null;
        $children = fn (string $table) => DB::table($table)->whereIntegerInRaw('entity_id', array_keys($this->entities))
            ->orderBy('entity_id')->cursor();

        foreach ($children('people') as $row) {
            $this->people[(int) $row->entity_id] = [
                'born_year' => $int($row->born_year), 'nation_id' => $eligible($row->nation_id), 'position' => $row->position,
            ];
        }
        foreach ($children('clubs') as $row) {
            $this->clubs[(int) $row->entity_id] = [
                'nation_id' => $eligible($row->nation_id), 'city' => $row->city, 'founded_year' => $int($row->founded_year),
            ];
        }
        foreach ($children('stadiums') as $row) {
            $this->stadiums[(int) $row->entity_id] = [
                'nation_id' => $eligible($row->nation_id), 'city' => $row->city,
                'capacity' => $int($row->capacity), 'opened_year' => $int($row->opened_year),
            ];
        }
        foreach ($children('nations') as $row) {
            $this->nations[(int) $row->entity_id] = ['confederation' => $row->confederation, 'fifa_code' => $row->fifa_code];
        }
        foreach ($children('national_teams') as $row) {
            $id = (int) $row->entity_id;
            $nation = $eligible($row->nation_id);
            if ($nation !== null) {
                $this->teamNation[$id] = $nation;
                if ($row->gender === TeamGender::Men->value) {
                    $this->nationalTeams[$id] = $nation;
                }
            }
        }
        foreach ($children('editions') as $row) {
            // The year the season ended: what a tournament or a season's winner is named by.
            $this->editions[(int) $row->entity_id] = ['competition_id' => (int) $row->competition_id, 'year' => (int) $row->last_year];
        }
    }

    /** The names come from every men's national team, popular or not: they name the nation, not the team. */
    private function loadFootballNames(): void
    {
        $teams = DB::table('national_teams')->join('entities', 'entities.id', '=', 'national_teams.entity_id')
            ->where('national_teams.gender', TeamGender::Men->value)->whereNotNull('national_teams.nation_id')
            ->select(['national_teams.nation_id', 'entities.name', 'entities.wikidata_qid'])->get()->all();
        $count = fn (object $team) => $this->counts[(string) $team->wikidata_qid] ?? 0;
        usort($teams, fn (object $a, object $b) => [$count($b), (string) $a->name] <=> [$count($a), (string) $b->name]);
        foreach ($teams as $team) {
            if (preg_match(self::NATIONAL_TEAM, (string) $team->name, $m) === 1 && TextNormalizer::norm($m[1]) !== '') {
                $this->footballNames[(int) $team->nation_id][] = $m[1];
            }
        }
    }

    private function loadFacts(): void
    {
        $int = fn (mixed $value) => $value === null ? null : (int) $value;
        $day = fn (mixed $value) => $value === null ? null : mb_substr((string) $value, 0, 10);
        // A fact table's rows whose entity columns are all eligible, without the conflicting ones.
        $rows = function (string $table, array $columns): Builder {
            $query = DB::table($table)->where(fn (Builder $where) => $where->whereNull("{$table}.confirmation")
                ->orWhereIn("{$table}.confirmation", [Confirmation::Single->value, Confirmation::Confirmed->value]));
            foreach ($columns as $column) {
                $query->whereIntegerInRaw("{$table}.{$column}", array_keys($this->entities));
            }

            return $query->select("{$table}.*")->orderBy("{$table}.id");
        };

        foreach ($rows('spells', ['person_id', 'team_id'])->where('spells.role', SpellRole::Player->value)->cursor() as $row) {
            $this->spells[] = [
                'person' => (int) $row->person_id, 'team' => (int) $row->team_id, 'loan' => (bool) $row->is_loan,
                'apps' => $int($row->league_apps), 'year' => $int($row->started_year),
                'ref' => $row->source_ref, 'retrieved' => $day($row->retrieved_at),
            ];
        }
        foreach ($rows('squads', ['edition_id', 'team_id', 'person_id'])->cursor() as $row) {
            $this->squads[] = [
                'edition' => (int) $row->edition_id, 'team' => (int) $row->team_id, 'person' => (int) $row->person_id,
                'shirt' => $int($row->shirt_number), 'ref' => $row->source_ref, 'retrieved' => $day($row->retrieved_at),
            ];
        }
        $honours = $rows('honours', ['winner_id'])->join('editions', 'editions.entity_id', '=', 'honours.edition_id')
            ->addSelect(['editions.competition_id', 'editions.last_year'])->cursor();
        foreach ($honours as $row) {
            $this->honours[] = [
                'competition' => (int) $row->competition_id, 'edition' => (int) $row->edition_id, 'year' => (int) $row->last_year,
                'winner' => (int) $row->winner_id, 'ref' => $row->source_ref, 'retrieved' => $day($row->retrieved_at),
            ];
        }
        foreach ($rows('club_stadiums', ['club_id', 'stadium_id'])->cursor() as $row) {
            $this->clubStadiums[] = [
                'club' => (int) $row->club_id, 'stadium' => (int) $row->stadium_id, 'from' => $int($row->from_year), 'to' => $int($row->to_year),
                'ref' => $row->source_ref, 'retrieved' => $day($row->retrieved_at),
            ];
        }
    }
}
