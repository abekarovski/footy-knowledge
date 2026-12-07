<?php

namespace App\Content\Generation;

use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\Stage;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Honour;
use App\Models\Stadium;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * The Step by Step candidates of the stadiums that reach the popularity threshold, with every clue the synced
 * catalogue gives: the stadium's own columns, its nation and the clubs that have it as a home stadium. No clue comes
 * from a conflicting home stadium row, and no clue names a person. With `content.step_by_step.stadium.rate_by_home_club`
 * a stadium is rated by the lower of its own sitelink count and the count of its best known home club, so a ground that
 * is known only through a small club is not easy.
 *
 * The ladder, hardest first (type, rank, fact, `match` rule): club_stage 1 (`club_stage:<edition>`, `club_stage`),
 * club_title 2 (`club_title:<edition>`, `club_title`), club_founded 3 (`club_founded:<club>`, `club_founded`), in_use 4
 * (`in_use`, `in_use`), opened 5 (`opened`, `opened`), capacity 6 (`capacity`), former_club 7 (`club:<club>`), place 8
 * (`place`, `place` with a city) and club 9 (`club:<club>`). One clue of each type. The edition clues name two different
 * editions (the stage clue takes the least known usable one first) and only editions that ended before the as-of year,
 * whose winner is not disputed, with a home club whose tenancy years, where known, cover the edition. "Located in" is one
 * clue, the city and the nation together, or whichever of the two there is.
 *
 * The static helpers of NationClues are the rules this builder shares with it.
 *
 * @phpstan-type Home array{club: Club, qid: string, sources: list<array{url: string, note: string}>, current: bool, rows: Collection<int, ClubStadium>}
 */
final class StadiumClues
{
    private const int CHUNK = 200;

    public function __construct(private readonly StepSources $sources) {}

    /**
     * @param  array<string, int>  $minSitelinks  by kind; `stadium` is read
     * @param  int|null  $asOfYear  an edition counts only when it ended before it; without one no edition clue is made
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear): array
    {
        $candidates = [];

        Entity::query()
            ->where('kind', EntityKind::Stadium)
            ->where('sitelinks', '>=', $minSitelinks['stadium'])
            ->whereNotNull('wikidata_qid')
            ->with(['aliases', 'stadium.nation.entity'])
            ->chunkById(self::CHUNK, function (Collection $entities) use (&$candidates, $asOfYear): void {
                $rows = ClubStadium::query()->whereIn('stadium_id', $entities->modelKeys())
                    ->with(['club.entity', 'club.nation.entity'])->get()->groupBy('stadium_id');
                $clubIds = $rows->flatten()->pluck('club_id')->unique()->all();
                $relations = ['edition.entity', 'edition.competition.entity'];
                $stages = EditionTeam::query()->whereIn('team_id', $clubIds)->where('team_kind', EntityKind::Club->value)
                    ->whereIn('stage', [Stage::Final->value, Stage::SemiFinal->value])->with($relations)->get()->groupBy('team_id');
                $honours = Honour::query()->whereIn('winner_id', $clubIds)->with($relations)->get()->groupBy('winner_id');
                $disputed = NationClues::disputedEditions([...$stages->flatten()->pluck('edition_id')->all(), ...$honours->flatten()->pluck('edition_id')->all()]);

                foreach ($entities as $entity) {
                    $stadium = $entity->stadium;

                    // The snapshot holds cities as stadiums (Moscow, Amsterdam): without a capacity or an opened year none
                    // is an answer.
                    if ($stadium !== null && ($stadium->capacity > 0 || $stadium->opened_year !== null)) {
                        $qid = (string) $entity->wikidata_qid;
                        $own = $rows->get($entity->id, new Collection);
                        $homes = $this->homes($own);
                        $editions = $this->editionClues($homes, $stages, $honours, $disputed, $asOfYear);
                        $candidates[] = new StepCandidate(
                            'stadium', $qid, $entity->name, $entity->sitelinks, NationClues::aliases($entity), null, [],
                            $this->clues($qid, $stadium, $own, $homes, $editions), $this->rating($entity->sitelinks, $homes),
                        );
                    }
                }
            });

        usort($candidates, fn (StepCandidate $a, StepCandidate $b): int => NationClues::number($a->qid) <=> NationClues::number($b->qid));

        return $candidates;
    }

    /**
     * Whether one of the club's rows at the stadium covers the whole edition: its years, where known, start no later and
     * end no earlier than the edition's.
     *
     * @param  Collection<int, ClubStadium>  $rows
     */
    private static function covers(Collection $rows, Edition $edition): bool
    {
        return $rows->contains(fn (ClubStadium $row): bool => ($row->from_year === null || $row->from_year <= $edition->first_year)
            && ($row->to_year === null || $row->to_year >= $edition->last_year));
    }

    /**
     * The clubs of one stadium, each once, by QID number, with the sources that say it is their home stadium and whether
     * it still is (a row without an end year). A club with a conflicting row for the stadium is left out. A row without a
     * reference is cited by the club's page.
     *
     * @param  Collection<int, ClubStadium>  $rows
     * @return list<Home>
     */
    private function homes(Collection $rows): array
    {
        $homes = [];

        foreach ($rows->groupBy('club_id') as $own) {
            if ($own->contains(fn (ClubStadium $row): bool => $row->confirmation === Confirmation::Conflicting)) {
                continue;
            }

            $row = $own->sortBy(fn (ClubStadium $row): array => [$row->to_year !== null, $row->from_year, $row->source_ref])->first();
            $qid = $row?->club->entity->wikidata_qid;

            if ($row !== null && $qid !== null) {
                $homes[] = [
                    'club' => $row->club,
                    'qid' => $qid,
                    'sources' => NationClues::rowSources($row, 'P115', 'home stadium') ?: [$this->sources->forColumn($qid, 'P115')],
                    'current' => $own->contains(fn (ClubStadium $row): bool => $row->to_year === null),
                    'rows' => $own,
                ];
            }
        }

        usort($homes, fn (array $a, array $b): int => NationClues::number($a['qid']) <=> NationClues::number($b['qid']));

        return $homes;
    }

    /**
     * The count the stadium's difficulty is read from: its own, or, with `rate_by_home_club`, the lower of its own and
     * the highest of the clubs that call it home (a club without a count is not counted).
     *
     * @param  list<Home>  $homes
     */
    private function rating(?int $sitelinks, array $homes): ?int
    {
        if ($sitelinks === null || ! config('content.step_by_step.stadium.rate_by_home_club')) {
            return $sitelinks;
        }

        $clubs = array_values(array_filter(
            array_map(fn (array $home): ?int => $home['club']->entity->sitelinks, $homes),
            fn (?int $count): bool => $count !== null,
        ));

        return $clubs === [] ? $sitelinks : min($sitelinks, max($clubs));
    }

    /**
     * The two edition clues: a home club that reached a final or a semi-final (and did not win) and a home club that won.
     * Each takes the least known usable edition; the title clue takes another edition than the stage clue.
     *
     * @param  list<Home>  $homes
     * @param  SupportCollection<int|string, Collection<int, EditionTeam>>  $stages  by club id
     * @param  SupportCollection<int|string, Collection<int, Honour>>  $honours  by club id
     * @param  array<int, true>  $disputed  by edition id
     * @return list<Clue> the stage clue, then the title clue, each when there is one
     */
    private function editionClues(array $homes, SupportCollection $stages, SupportCollection $honours, array $disputed, ?int $asOfYear): array
    {
        $stageOptions = [];
        $titleOptions = [];

        foreach ($homes as $home) {
            $clubId = $home['club']->entity_id;
            $won = [];

            foreach ($honours->get($clubId, new Collection) as $honour) {
                $won[$honour->edition_id] = true;

                if (! isset($disputed[$honour->edition_id]) && $honour->confirmation !== Confirmation::Conflicting && self::covers($home['rows'], $honour->edition)) {
                    $option = $this->edition($honour->edition, 'club_title', 2, 'Home of the winners of the', NationClues::rowSources($honour, 'P1346', 'winner'), $home, $asOfYear,
                        ['rule' => 'club_title', 'edition' => (string) $honour->edition->entity->wikidata_qid]);
                    $option === null || $titleOptions[] = $option;
                }
            }

            foreach ($stages->get($clubId, new Collection) as $team) {
                if ($team->stage === null || isset($won[$team->edition_id]) || isset($disputed[$team->edition_id])
                    || $team->confirmation === Confirmation::Conflicting || ! self::covers($home['rows'], $team->edition)) {
                    continue;
                }

                $verb = $team->stage === Stage::Final ? 'Home of a finalist of the' : 'Home of a semi-finalist of the';
                $option = $this->edition($team->edition, 'club_stage', 1, $verb, NationClues::rowSources($team, 'P1923', 'team'), $home, $asOfYear,
                    ['rule' => 'club_stage', 'edition' => (string) $team->edition->entity->wikidata_qid, 'stage' => $team->stage->value]);
                $option === null || $stageOptions[] = $option;
            }
        }

        $stage = NationClues::pick($stageOptions, 1);
        $taken = array_map(fn (Clue $clue): string => $clue->keys[0], $stage);
        $title = NationClues::pick(array_values(array_filter($titleOptions, fn (array $option): bool => ! in_array($option['clue']->keys[0], $taken, true))), 1);

        return [...$stage, ...$title];
    }

    /**
     * A clue naming an edition and, without a name, one of the stadium's clubs: null when the edition has not ended or
     * nothing can be cited. The source of the edition row comes first, the club's home stadium row second.
     *
     * @param  list<array{url: string, note: string}>  $sources
     * @param  Home  $home
     * @param  array<string, int|string>  $match
     * @return array{clue: Clue, qid: string, year: int}|null
     */
    private function edition(Edition $edition, string $type, int $rank, string $verb, array $sources, array $home, ?int $asOfYear, array $match): ?array
    {
        $competition = $edition->competition->entity;
        $qid = $edition->entity->wikidata_qid;

        if ($qid === null || $competition->wikidata_qid === null || $sources === [] || ! NationClues::isClosed($edition, $asOfYear)) {
            return null;
        }

        return [
            'clue' => new Clue(
                $type, $rank, "$verb {$edition->season} {$competition->name}", $edition->entity->sitelinks ?? 0, [...$sources, ...$home['sources']],
                [$competition->wikidata_qid], "$type:$qid", ["edition:$qid"], $match,
            ),
            'qid' => $qid,
            'year' => $edition->first_year,
        ];
    }

    /**
     * @param  Collection<int, ClubStadium>  $own  every home stadium row of the stadium
     * @param  list<Home>  $homes
     * @param  list<Clue>  $editions  the stage clue and the title clue
     * @return list<Clue> in ladder order
     */
    private function clues(string $qid, Stadium $stadium, Collection $own, array $homes, array $editions): array
    {
        $current = array_values(array_filter($homes, fn (array $home): bool => $home['current']));
        $former = array_values(array_filter($homes, fn (array $home): bool => ! $home['current']));

        $founded = [];
        $clubs = [];
        $oldClubs = [];

        foreach ($current as $home) {
            $club = $home['club']->entity;
            $sitelinks = $club->sitelinks ?? 0;
            $year = $home['club']->founded_year;

            if ($year !== null) {
                $sources = [$this->sources->forColumn($home['qid'], 'P571'), ...$home['sources']];
                $clue = new Clue('club_founded', 3, "Home of a club founded in $year", $sitelinks, $sources, [$home['qid']], "club_founded:{$home['qid']}", [], ['rule' => 'club_founded', 'year' => $year]);
                $founded[] = ['clue' => $clue, 'qid' => $home['qid'], 'year' => $year];
            }

            $clue = new Clue('club', 9, "Home of {$club->name}", $sitelinks, $home['sources'], [$home['qid']], "club:{$home['qid']}", ["entity:{$home['qid']}"]);
            $clubs[] = ['clue' => $clue, 'qid' => $home['qid'], 'year' => 0];
        }

        foreach ($former as $home) {
            $club = $home['club']->entity;
            $clue = new Clue('former_club', 7, "Former home of {$club->name}", $club->sitelinks ?? 0, $home['sources'], [$home['qid']], "club:{$home['qid']}", ["entity:{$home['qid']}"]);
            $oldClubs[] = ['clue' => $clue, 'qid' => $home['qid'], 'year' => 0];
        }

        $stage = array_values(array_filter($editions, fn (Clue $clue): bool => $clue->type === 'club_stage'));
        $title = array_values(array_filter($editions, fn (Clue $clue): bool => $clue->type === 'club_title'));

        return array_values(array_filter([
            ...$stage,
            ...$title,
            ...NationClues::pick($founded, 1),
            $this->inUse($own),
            $this->opened($qid, $stadium),
            $this->capacity($qid, $stadium),
            ...NationClues::pick($oldClubs, 1, most: true),
            $this->place($qid, $stadium, $homes),
            ...NationClues::pick($clubs, 1, most: true),
        ]));
    }

    private function capacity(string $qid, Stadium $stadium): ?Clue
    {
        if ($stadium->capacity === null || $stadium->capacity <= 0) {
            return null;
        }

        return new Clue('capacity', 6, 'Holds '.number_format($stadium->capacity).' spectators', 0, [$this->sources->forColumn($qid, 'P1083')], [], 'capacity');
    }

    private function opened(string $qid, Stadium $stadium): ?Clue
    {
        if ($stadium->opened_year === null) {
            return null;
        }

        return new Clue(
            'opened', 5, "Opened in {$stadium->opened_year}", 0, [$this->sources->forColumn($qid, 'P1619')], [], 'opened', [],
            ['rule' => 'opened', 'year' => $stadium->opened_year],
        );
    }

    /**
     * "A home ground since <year>": the earliest start year of the stadium's home rows, when a club still has it as its
     * home. The first row by year, then club QID number and source reference is the one cited.
     *
     * @param  Collection<int, ClubStadium>  $own
     */
    private function inUse(Collection $own): ?Clue
    {
        $rows = $own->filter(fn (ClubStadium $row): bool => $row->confirmation !== Confirmation::Conflicting && $row->club->entity->wikidata_qid !== null);

        if (! $rows->contains(fn (ClubStadium $row): bool => $row->to_year === null)) {
            return null;
        }

        $first = $rows->filter(fn (ClubStadium $row): bool => $row->from_year !== null)
            ->sortBy(fn (ClubStadium $row): array => [$row->from_year, NationClues::number((string) $row->club->entity->wikidata_qid), $row->source_ref])->first();

        if ($first === null) {
            return null;
        }

        $club = (string) $first->club->entity->wikidata_qid;
        $sources = NationClues::rowSources($first, 'P115', 'home stadium') ?: [$this->sources->forColumn($club, 'P115')];

        return new Clue(
            'in_use', 4, "A home ground since {$first->from_year}", 0, $sources, [], 'in_use', [], ['rule' => 'in_use', 'year' => (int) $first->from_year],
        );
    }

    /**
     * Where the stadium is, in one clue: its city and nation, else whichever it has. The nation is the stored one, else
     * the one all its clubs share. A match names the nation only when it is the stored one (the counter reads
     * `stadiums.nation_id`); a nation taken from the clubs is a clue, not a part of the predicate, which then counts every
     * stadium of that city, at least as many as are true.
     *
     * @param  list<Home>  $homes
     */
    private function place(string $qid, Stadium $stadium, array $homes): ?Clue
    {
        $nation = $stadium->nation;
        $stored = $nation !== null && $nation->entity->wikidata_qid !== null;
        $sources = [$this->sources->forColumn($qid, 'P131, P17')];

        if (! $stored) {
            $nation = null;

            if ($homes !== [] && count(array_unique(array_map(fn (array $home): ?int => $home['club']->nation_id, $homes))) === 1
                && $homes[0]['club']->nation?->entity->wikidata_qid !== null) {
                $nation = $homes[0]['club']->nation;
                $sources = [...$homes[0]['sources'], $this->sources->forColumn($homes[0]['qid'], 'P159, P131, P17')];
            }
        }

        $city = mb_trim((string) $stadium->city);
        $nationQid = $nation?->entity->wikidata_qid;

        if ($nation === null || $nationQid === null) {
            if ($city === '') {
                return null;
            }

            return new Clue(
                'place', 8, "Located in $city", 0, [$this->sources->forColumn($qid, 'P131')], [], 'place', ['place'], ['rule' => 'place', 'city' => $city],
            );
        }

        $name = $nation->entity->name;
        $text = $city === '' ? "Located in $name" : "Located in $city, $name";
        $match = $city === '' ? null : ['rule' => 'place', 'city' => $city, ...($stored ? ['nation' => $nationQid] : [])];

        if ($city !== '' && ! $stored) {
            $sources = [$this->sources->forColumn($qid, 'P131'), ...$sources];
        }

        return new Clue('place', 8, $text, $nation->entity->sitelinks ?? 0, $sources, [$nationQid], 'place', ['place', "entity:$nationQid"], $match);
    }
}
