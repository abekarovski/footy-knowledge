<?php

namespace App\Content\Generation;

use App\Enums\CompetitionType;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\PuzzleCategory;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Support\TextNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Every pair the catalogue tables can give a generated Connections puzzle, per category. Reads only, with the query
 * builder (no model per row, no HTTP).
 *
 * A fact row a pair rests on is never one the sources disagree about (confirmation `conflicting`) or one config
 * content.connections.excluded names as wrong (a title, a club's founding year); where a rule asks that something is
 * the only one (a club's stadium, a player's nation or current club, an edition's winner), such rows count against it.
 * Every linked entity has a Wikidata QID; a player and a club also have at least the given number of sitelinks (none
 * stored counts as below). Only player spells count.
 *
 * @phpstan-type Item array{id: int, qid: string, name: string, sitelinks: int, kind: string}
 * @phpstan-type Winners array{qid: string, id: int, name: string, international: bool, pairs: list<Pair>}
 */
class ConnectionsPool
{
    /** A club is recent when it played in, or won, an edition ending this year or later, */
    private const int RECENT_YEAR = 2020;

    /** or played a match on this day or later. */
    private const string RECENT_DAY = '2020-07-01';

    /** The league appearances for his one national team that make a player known by it. */
    private const int CAPS = 50;

    /** A player's open club spell is taken as current when it started this year or later. */
    private const int CURRENT_FROM = 2018;

    /** Ids per `in` list. */
    private const int CHUNK = 5000;

    /**
     * @return list<Pair>
     *
     * @throws LogicException for WinnerYear, whose pairs come per competition (winners())
     */
    public function pairs(PuzzleCategory $category, int $minSitelinks): array
    {
        return match ($category) {
            PuzzleCategory::ClubStadium => $this->clubStadiums($minSitelinks),
            PuzzleCategory::ClubCity => $this->clubCities($minSitelinks),
            PuzzleCategory::ClubFounded => $this->clubFoundings($minSitelinks),
            PuzzleCategory::PlayerNationalTeam => $this->playerNations($minSitelinks),
            PuzzleCategory::PlayerClub => $this->playerClubs($minSitelinks),
            PuzzleCategory::WinnerYear => throw new LogicException('Winner pairs come per competition: use winners().'),
        };
    }

    /**
     * Per competition with at least one usable title, sorted by QID: winner and season of every edition with exactly
     * one honours row. A club winner needs the popularity threshold; a national team winner is shown by its nation's
     * name (without a nation it is left out) and linked as the team; any other winner is left out.
     *
     * @return list<Winners>
     */
    public function winners(int $minSitelinks): array
    {
        $single = DB::table('honours')->select('edition_id')->groupBy('edition_id')->havingRaw('COUNT(*) = 1');
        $rows = $this->undisputed(DB::table('honours as h'), 'h')
            ->whereNotIn('h.id', $this->excludedHonours())
            ->joinSub($single, 'single', 'single.edition_id', '=', 'h.edition_id')
            ->join('editions as ed', 'ed.entity_id', '=', 'h.edition_id')
            ->join('entities as ee', 'ee.id', '=', 'ed.entity_id')
            ->join('competitions as c', 'c.entity_id', '=', 'ed.competition_id')
            ->join('entities as ce', 'ce.id', '=', 'c.entity_id')
            ->join('entities as w', 'w.id', '=', 'h.winner_id')
            ->leftJoin('national_teams as t', 't.entity_id', '=', 'w.id')
            ->leftJoin('entities as n', 'n.id', '=', 't.nation_id')
            ->whereNotNull('ee.wikidata_qid')
            ->whereNotNull('ce.wikidata_qid')
            ->whereNotNull('w.wikidata_qid')
            ->orderBy('h.id')
            ->get([
                'ce.id as competition_id', 'ce.wikidata_qid as competition_qid', 'ce.name as competition_name', 'c.type',
                'ee.id as edition_id', 'ee.wikidata_qid as edition_qid', 'ee.sitelinks as edition_sitelinks', 'ed.season',
                'w.id as winner_id', 'w.wikidata_qid as winner_qid', 'w.kind', 'w.name as winner_name',
                'w.sitelinks as winner_sitelinks', 'n.name as nation_name',
            ]);

        $competitions = [];
        foreach ($rows as $row) {
            $name = match (EntityKind::from($row->kind)) {
                EntityKind::Club => $row->winner_sitelinks !== null && (int) $row->winner_sitelinks >= $minSitelinks ? $row->winner_name : null,
                EntityKind::NationalTeam => $row->nation_name,
                default => null,
            };
            if ($name === null) {
                continue;
            }

            $competitions[$row->competition_qid] ??= [
                'qid' => (string) $row->competition_qid,
                'id' => (int) $row->competition_id,
                'name' => (string) $row->competition_name,
                'international' => CompetitionType::from($row->type) === CompetitionType::International,
                'pairs' => [],
            ];
            $competitions[$row->competition_qid]['pairs'][] = new Pair(
                key: "$row->winner_qid|$row->edition_qid",
                left: ['text' => (string) $name, 'entity_id' => (int) $row->winner_id],
                right: ['text' => (string) $row->season, 'entity_id' => (int) $row->edition_id],
                uses: ["e:$row->winner_qid", "e:$row->edition_qid", ...$this->texts((string) $name, (string) $row->season)],
                avoids: [],
                score: min((int) $row->winner_sitelinks, (int) $row->edition_sitelinks),
            );
        }
        ksort($competitions, SORT_STRING);

        return array_values($competitions);
    }

    /**
     * Stadium to club: the club has exactly one open home row, at a stadium where no other club has an open one.
     *
     * @return list<Pair>
     */
    private function clubStadiums(int $minSitelinks): array
    {
        $open = DB::table('club_stadiums')->whereNull('to_year')->orderBy('id')->get(['club_id', 'stadium_id', 'confirmation']);
        $byClub = $open->groupBy('club_id');
        $tenants = $open->groupBy('stadium_id')->map(fn ($rows) => $rows->pluck('club_id')->unique()->count());

        $clubs = $this->recentClubs($minSitelinks);
        $homes = [];
        foreach (array_keys($clubs) as $id) {
            $rows = $byClub->get($id);
            if ($rows === null || $rows->count() !== 1) {
                continue;
            }
            $home = $rows->first();
            if ($home->confirmation !== Confirmation::Conflicting->value && $tenants->get($home->stadium_id) === 1) {
                $homes[$id] = (int) $home->stadium_id;
            }
        }

        $stadiums = $this->entities(array_values($homes));
        $pairs = [];
        foreach ($homes as $clubId => $stadiumId) {
            $stadium = $stadiums[$stadiumId] ?? null;
            if ($stadium !== null) {
                $pairs[] = $this->linked($stadium, $clubs[$clubId], min($stadium['sitelinks'], $clubs[$clubId]['sitelinks']));
            }
        }

        return $pairs;
    }

    /**
     * Club to city, for a city the catalogue writes at least twice (clubs.city and stadiums.city, compared by
     * TextNormalizer::norm()): a spelling seen once is more likely an odd one. A club whose name holds the city
     * (holdsCity()) is left out: the name would give the answer away.
     *
     * @return list<Pair>
     */
    private function clubCities(int $minSitelinks): array
    {
        $seen = [];
        foreach (['clubs', 'stadiums'] as $table) {
            foreach (DB::table($table)->whereNotNull('city')->pluck('city') as $city) {
                $norm = TextNormalizer::norm($city);
                $seen[$norm] = ($seen[$norm] ?? 0) + 1;
            }
        }

        return $this->clubColumn($minSitelinks, 'city', fn (array $club, string $city) => TextNormalizer::norm($city) !== ''
            && $seen[TextNormalizer::norm($city)] >= 2 && ! $this->holdsCity($club['name'], $city));
    }

    /**
     * Whether a club's name holds its city: as written, letter case aside ("Southampton F.C.", "Udinese Calcio" for
     * Udine), or as TextNormalizer::norm() reads both, so accents and punctuation aside ("FC Zürich" for Zurich).
     */
    private function holdsCity(string $name, string $city): bool
    {
        $norm = TextNormalizer::norm($city);

        return str_contains(mb_strtolower($name), mb_strtolower($city))
            || ($norm !== '' && str_contains(TextNormalizer::norm($name), $norm));
    }

    /**
     * Club to founding year, unless the club's name gives the year away (givesAway()) or config
     * content.connections.excluded names the year as wrong.
     *
     * @return list<Pair>
     */
    private function clubFoundings(int $minSitelinks): array
    {
        $wrong = (array) config('content.connections.excluded.founded_years');

        return $this->clubColumn($minSitelinks, 'founded_year', fn (array $club, string $year) => ! $this->givesAway($club['name'], (int) $year)
            && (string) ($wrong[$club['qid']] ?? '') !== $year);
    }

    /**
     * Whether a name tells the year: it holds the year ("Como 1907"), or its last two digits as a number of their own
     * ("Schalke 04" for 1904), not as part of a longer number.
     */
    private function givesAway(string $name, int $year): bool
    {
        return str_contains($name, (string) $year) || preg_match(sprintf('/(?<!\d)%02d(?!\d)/', $year % 100), $name) === 1;
    }

    /**
     * A recent club to the value of one of its columns, shown as text and linked to nothing.
     *
     * @param  'city'|'founded_year'  $column
     * @param  callable(Item, string): bool  $usable  whether the club can be asked about with that value
     * @return list<Pair>
     */
    private function clubColumn(int $minSitelinks, string $column, callable $usable): array
    {
        $clubs = $this->recentClubs($minSitelinks);
        $values = [];
        foreach (array_chunk(array_keys($clubs), self::CHUNK) as $ids) {
            $values += DB::table('clubs')->whereIn('entity_id', $ids)->whereNotNull($column)->pluck($column, 'entity_id')->all();
        }

        $pairs = [];
        foreach ($clubs as $id => $club) {
            $value = isset($values[$id]) ? (string) $values[$id] : null;
            if ($value === null || ! $usable($club, $value)) {
                continue;
            }
            $pairs[] = new Pair(
                key: "{$club['qid']}|$value",
                left: ['text' => $club['name'], 'entity_id' => $club['id']],
                right: ['text' => $value, 'entity_id' => null],
                uses: ["e:{$club['qid']}", ...$this->texts($club['name'], $value)],
                avoids: [],
                score: $club['sitelinks'],
            );
        }

        return $pairs;
    }

    /**
     * @return list<Pair>
     */
    private function playerNations(int $minSitelinks): array
    {
        $pairs = [];
        foreach ($this->cappedPlayers($minSitelinks) as [$player, $nation]) {
            $pairs[] = $this->linked($player, $nation, $player['sitelinks']);
        }

        return $pairs;
    }

    /**
     * A capped player (cappedPlayers()) to his current club: his only open club spell, started CURRENT_FROM or later,
     * at a recent club. The pair avoids every other club he has a spell at.
     *
     * @return list<Pair>
     */
    private function playerClubs(int $minSitelinks): array
    {
        $players = [];
        foreach ($this->cappedPlayers($minSitelinks) as [$player]) {
            $players[$player['id']] = $player;
        }
        $spells = [];
        foreach (array_chunk(array_keys($players), self::CHUNK) as $ids) {
            $rows = DB::table('spells')
                ->where('role', SpellRole::Player->value)
                ->where('team_kind', EntityKind::Club->value)
                ->whereIn('person_id', $ids)
                ->orderBy('id')
                ->get(['person_id', 'team_id', 'started_year', 'ended_year', 'confirmation']);
            foreach ($rows as $row) {
                $spells[$row->person_id][] = $row;
            }
        }

        $clubs = $this->recentClubs($minSitelinks);
        $current = [];
        foreach ($players as $id => $player) {
            $open = array_values(array_filter($spells[$id] ?? [], fn (object $spell) => $spell->ended_year === null));
            if (count($open) === 1 && (int) $open[0]->started_year >= self::CURRENT_FROM
                && $open[0]->confirmation !== Confirmation::Conflicting->value && isset($clubs[$open[0]->team_id])) {
                $current[$id] = (int) $open[0]->team_id;
            }
        }

        $others = [];
        foreach ($current as $id => $clubId) {
            $others[$id] = array_values(array_unique(array_filter(
                array_map(fn (object $spell) => (int) $spell->team_id, $spells[$id]),
                fn (int $teamId) => $teamId !== $clubId,
            )));
        }
        $former = $this->entities(array_merge([], ...array_values($others)));

        $pairs = [];
        foreach ($current as $id => $clubId) {
            $avoids = [];
            foreach ($others[$id] as $teamId) {
                if (isset($former[$teamId])) {
                    $avoids[] = "e:{$former[$teamId]['qid']}";
                }
            }
            $pairs[] = $this->linked($players[$id], $clubs[$clubId], min($players[$id]['sitelinks'], $clubs[$clubId]['sitelinks']), $avoids);
        }

        return $pairs;
    }

    /**
     * The popular players whose appearances for men's national teams are all for one nation and add up to CAPS or
     * more, each with that nation.
     *
     * @return list<array{Item, Item}>
     */
    private function cappedPlayers(int $minSitelinks): array
    {
        $nationOf = DB::table('spells as s')
            ->join('national_teams as t', 't.entity_id', '=', 's.team_id')
            ->where('s.role', SpellRole::Player->value)
            ->where('t.gender', TeamGender::Men->value)
            ->where('s.league_apps', '>', 0)
            ->groupBy('s.person_id')
            ->havingRaw('COUNT(DISTINCT t.nation_id) = 1 AND SUM(t.nation_id IS NULL) = 0')
            ->havingRaw(
                'SUM(CASE WHEN s.confirmation IS NULL OR s.confirmation <> ? THEN s.league_apps ELSE 0 END) >= ?',
                [Confirmation::Conflicting->value, self::CAPS],
            )
            ->orderBy('s.person_id')
            ->selectRaw('s.person_id, MIN(t.nation_id) as nation_id')
            ->pluck('nation_id', 'person_id')
            ->all();

        $players = $this->entities(array_keys($nationOf), $minSitelinks);
        $nations = $this->entities(array_map(intval(...), array_values($nationOf)));

        $capped = [];
        foreach ($players as $id => $player) {
            $nation = $nations[(int) $nationOf[$id]] ?? null;
            if ($nation !== null) {
                $capped[] = [$player, $nation];
            }
        }

        return $capped;
    }

    /**
     * The popular clubs that are recent: in an edition ending RECENT_YEAR or later, its winner, or in a match played
     * on RECENT_DAY or later.
     *
     * @return array<int, Item> by entity id
     */
    private function recentClubs(int $minSitelinks): array
    {
        $recentEditions = fn (string $table) => $this->undisputed(DB::table("$table as f"), 'f')
            ->join('editions as ed', 'ed.entity_id', '=', 'f.edition_id')
            ->where('ed.last_year', '>=', self::RECENT_YEAR);
        $recentMatches = fn (string $side) => $this->undisputed(DB::table('matches as m'), 'm')
            ->where("m.{$side}_team_kind", EntityKind::Club->value)
            ->where('m.played_on', '>=', self::RECENT_DAY)
            ->distinct()
            ->pluck("m.{$side}_team_id");

        $ids = $recentEditions('edition_teams')->where('f.team_kind', EntityKind::Club->value)->distinct()->pluck('f.team_id')
            // A winner can be of any kind: the filter on clubs below drops the others.
            ->concat($recentEditions('honours')->whereNotIn('f.id', $this->excludedHonours())->distinct()->pluck('f.winner_id'))
            ->concat($recentMatches('home'))
            ->concat($recentMatches('away'))
            ->map(fn (mixed $id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return array_filter($this->entities($ids, $minSitelinks), fn (array $item) => $item['kind'] === EntityKind::Club->value);
    }

    /**
     * The honours rows config content.connections.excluded names as wrong. They are left out of what is read, not out
     * of the count of an edition's titles.
     *
     * @return list<int>
     */
    private function excludedHonours(): array
    {
        $ids = [];
        foreach ((array) config('content.connections.excluded.honours') as $title) {
            $rows = DB::table('honours as h')
                ->join('entities as e', 'e.id', '=', 'h.edition_id')
                ->join('entities as w', 'w.id', '=', 'h.winner_id')
                ->where('e.wikidata_qid', $title['edition'])
                ->where('w.wikidata_qid', $title['winner'])
                ->pluck('h.id');
            foreach ($rows as $id) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * The entities of $ids that have a QID, in id order; with $minSitelinks only those with at least that many.
     *
     * @param  array<int, int>  $ids
     * @return array<int, Item> by entity id
     */
    private function entities(array $ids, ?int $minSitelinks = null): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        $entities = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = DB::table('entities')
                ->whereIn('id', $chunk)
                ->whereNotNull('wikidata_qid')
                ->when($minSitelinks !== null, fn (Builder $q) => $q->where('sitelinks', '>=', $minSitelinks))
                ->orderBy('id')
                ->get(['id', 'wikidata_qid', 'name', 'sitelinks', 'kind']);
            foreach ($rows as $row) {
                $entities[(int) $row->id] = [
                    'id' => (int) $row->id, 'qid' => (string) $row->wikidata_qid, 'name' => (string) $row->name,
                    'sitelinks' => (int) $row->sitelinks, 'kind' => (string) $row->kind,
                ];
            }
        }

        return $entities;
    }

    /**
     * A pair of two entities.
     *
     * @param  Item  $left
     * @param  Item  $right
     * @param  list<string>  $avoids
     */
    private function linked(array $left, array $right, int $score, array $avoids = []): Pair
    {
        return new Pair(
            key: "{$left['qid']}|{$right['qid']}",
            left: ['text' => $left['name'], 'entity_id' => $left['id']],
            right: ['text' => $right['name'], 'entity_id' => $right['id']],
            uses: ["e:{$left['qid']}", "e:{$right['qid']}", ...$this->texts($left['name'], $right['name'])],
            avoids: $avoids,
            score: $score,
        );
    }

    /**
     * What a pair's two texts use: no puzzle shows two left or two right texts that read the same.
     *
     * @return list<string>
     */
    private function texts(string $left, string $right): array
    {
        return ['l:'.TextNormalizer::norm($left), 'r:'.TextNormalizer::norm($right)];
    }

    /** The query without the rows of $alias the sources disagree about. */
    private function undisputed(Builder $query, string $alias): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull("$alias.confirmation")
            ->orWhere("$alias.confirmation", '!=', Confirmation::Conflicting->value));
    }
}
