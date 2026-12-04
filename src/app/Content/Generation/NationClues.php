<?php

namespace App\Content\Generation;

use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Honour;
use App\Models\NationalTeam;
use App\Models\Spell;
use Illuminate\Database\Eloquent\Collection;

/**
 * The Step by Step candidates of the nations whose men's national team reaches the popularity threshold, with every
 * clue the synced catalogue gives about that team and its nation. No clue comes from a conflicting row, from a spell
 * without an end year or from an edition that did not end before the as-of year.
 *
 * The static helpers are the rules this builder shares with StadiumClues and CompetitionClues.
 */
final class NationClues
{
    private const int CHUNK = 100;

    /** The counts candidates() was given. */
    private Sitelinks $sitelinks;

    public function __construct(private readonly StepSources $sources) {}

    public static function number(string $qid): int
    {
        return (int) mb_substr($qid, 1);
    }

    /** @return list<string> the stored alias texts, in an order that does not depend on the database */
    public static function aliases(Entity $entity): array
    {
        $aliases = [];

        foreach ($entity->aliases as $alias) {
            $aliases[] = $alias->alias;
        }

        sort($aliases, SORT_STRING);

        return $aliases;
    }

    /**
     * The sources of a fact row: its own and, when set, the second one. Empty when no page can be built.
     *
     * @param  string  $property  the Wikidata property the row is read from
     * @param  string  $what  what a row of another source says
     * @return list<array{url: string, note: string}>
     */
    public static function rowSources(Spell|Honour|EditionTeam|ClubStadium $row, string $property, string $what): array
    {
        $references = [
            [$row->source, $row->source_ref, $row->retrieved_at],
            [$row->second_source, $row->second_source_ref, $row->second_retrieved_at],
        ];
        $sources = [];

        foreach ($references as [$source, $ref, $retrievedAt]) {
            $built = $source === null ? null : StepSources::forRow($source, $ref, $source === FactSource::Wikidata ? $property : $what, $retrievedAt);

            if ($built !== null) {
                $sources[] = $built;
            }
        }

        return $sources;
    }

    /** Whether the edition ended before the as-of year; without such a year no edition counts. */
    public static function isClosed(Edition $edition, ?int $asOfYear): bool
    {
        return $asOfYear !== null && $edition->last_year < $asOfYear;
    }

    /**
     * The editions whose winner the sources disagree on: nothing about who won them, or how far a team got, is used.
     *
     * @param  array<int>  $editionIds
     * @return array<int, true> by edition id
     */
    public static function disputedEditions(array $editionIds): array
    {
        $ids = Honour::query()->whereIn('edition_id', $editionIds)->where('confirmation', Confirmation::Conflicting)->pluck('edition_id');
        $disputed = [];

        foreach ($ids as $id) {
            $disputed[(int) $id] = true;
        }

        return $disputed;
    }

    /**
     * The clues of the first $limit options: the fewest (or the most) sitelinks of the entity the clue names first,
     * then the lower QID number of that entity, then the earlier year. Of options with the same text only the first
     * counts.
     *
     * @param  list<array{clue: Clue, qid: string, year: int}>  $options
     * @return list<Clue>
     */
    public static function pick(array $options, int $limit, bool $most = false): array
    {
        $direction = $most ? -1 : 1;

        usort($options, fn (array $a, array $b): int => $direction * ($a['clue']->sitelinks <=> $b['clue']->sitelinks)
            ?: [self::number($a['qid']), $a['year']] <=> [self::number($b['qid']), $b['year']]
            ?: strcmp($a['clue']->text, $b['clue']->text));

        $clues = [];

        foreach ($options as $option) {
            $clues[$option['clue']->text] ??= $option['clue'];
        }

        return array_slice(array_values($clues), 0, $limit);
    }

    /**
     * @param  array<string, int>  $minSitelinks  by kind; `nation` and `player` are read
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear, Sitelinks $sitelinks): array
    {
        $this->sitelinks = $sitelinks;
        $candidates = [];

        foreach (array_chunk($this->teams($minSitelinks['nation']), self::CHUNK) as $teams) {
            array_push($candidates, ...$this->nations($teams, $minSitelinks['player'], $asOfYear));
        }

        usort($candidates, fn (StepCandidate $a, StepCandidate $b): int => self::number($a->qid) <=> self::number($b->qid));

        return $candidates;
    }

    /**
     * The men's national team of every nation, when it reaches the threshold. Of several teams of one nation the one
     * with the most sitelinks counts, on a tie the lower QID number.
     *
     * @return list<NationalTeam>
     */
    private function teams(int $min): array
    {
        $teams = [];

        NationalTeam::query()
            ->where('gender', TeamGender::Men)
            ->whereNotNull('nation_id')
            ->with(['entity', 'nation.entity.aliases'])
            ->chunkById(500, function (Collection $chunk) use (&$teams): void {
                foreach ($chunk as $team) {
                    if ($team->entity->wikidata_qid === null || $team->nation?->entity->wikidata_qid === null) {
                        continue;
                    }

                    $held = $teams[$team->nation_id] ?? null;

                    if ($held === null || [$this->sitelinks->of($team->entity->wikidata_qid), self::number((string) $held->entity->wikidata_qid)]
                        > [$this->sitelinks->of($held->entity->wikidata_qid), self::number($team->entity->wikidata_qid)]) {
                        $teams[$team->nation_id] = $team;
                    }
                }
            });

        return array_values(array_filter($teams, fn (NationalTeam $team): bool => StepDifficulty::eligible($this->sitelinks->of($team->entity->wikidata_qid), $min)));
    }

    /**
     * The candidates of some nations, their facts read together.
     *
     * @param  list<NationalTeam>  $teams
     * @return list<StepCandidate>
     */
    private function nations(array $teams, int $minPlayer, ?int $asOfYear): array
    {
        $teamIds = array_map(fn (NationalTeam $team): int => $team->entity_id, $teams);
        $relations = ['edition.entity', 'edition.competition.entity'];

        $spells = Spell::query()
            ->whereIn('team_id', $teamIds)->where('team_kind', EntityKind::NationalTeam)->where('role', SpellRole::Player)
            ->with('person.entity')->get()->groupBy('team_id');
        $honours = Honour::query()->whereIn('winner_id', $teamIds)->with($relations)->get()->groupBy('winner_id');
        $appearances = EditionTeam::query()->whereIn('team_id', $teamIds)->with($relations)->get()->groupBy('team_id');
        $disputed = self::disputedEditions($honours->flatten()->pluck('edition_id')->all());
        $clubs = Club::query()->whereIn('nation_id', array_map(fn (NationalTeam $team): ?int => $team->nation_id, $teams))
            ->with('entity')->get()->groupBy('nation_id');

        $candidates = [];

        foreach ($teams as $team) {
            $nation = $team->nation;

            if ($nation === null) {
                continue;
            }

            $teamQid = (string) $team->entity->wikidata_qid;
            $qid = (string) $nation->entity->wikidata_qid;
            $players = $this->players($spells->get($team->entity_id, new Collection), $minPlayer, [$teamQid, $qid]);
            $won = [];
            $honourOptions = [];

            foreach ($honours->get($team->entity_id, new Collection) as $honour) {
                $won[$honour->edition_id] = true;

                if (! isset($disputed[$honour->edition_id])) {
                    $honourOptions[] = $this->edition($honour->edition, 'honour', 3, 'Won the', self::rowSources($honour, 'P1346', 'winner'), $asOfYear);
                }
            }

            $appearanceOptions = [];

            foreach ($appearances->get($team->entity_id, new Collection) as $appearance) {
                if (! isset($won[$appearance->edition_id]) && $appearance->confirmation !== Confirmation::Conflicting) {
                    $appearanceOptions[] = $this->edition($appearance->edition, 'appearance', 2, 'Played at the', self::rowSources($appearance, 'P1923', 'team'), $asOfYear);
                }
            }

            $first = self::pick($this->playerClues($players, 'first_player', 1), 1);
            $others = array_values(array_filter(
                $this->playerClues($players, 'top_player', 6),
                fn (array $option): bool => $first === [] || $option['clue']->text !== $first[0]->text,
            ));

            $clues = [
                ...$first,
                ...self::pick(array_values(array_filter($appearanceOptions)), 2),
                ...self::pick(array_values(array_filter($honourOptions)), 2),
            ];

            if ($nation->confederation !== null) {
                $clues[] = new Clue('confederation', 4, "A member of {$nation->confederation->value}", 0, [$this->sources->forColumn($qid, 'P463')], []);
            }

            array_push($clues, ...self::pick($this->clubClues($clubs->get($nation->entity_id, new Collection)), 1, most: true));
            array_push($clues, ...self::pick($others, 1, most: true));

            if ($nation->fifa_code !== null) {
                $clues[] = new Clue('fifa_code', 7, "Its FIFA code is {$nation->fifa_code}", 0, [$this->sources->forColumn($qid, 'P3441')], []);
            }

            $candidates[] = new StepCandidate(
                'nation', $qid, $nation->entity->name, $this->sitelinks->of($teamQid), self::aliases($nation->entity), null, [$teamQid], $clues,
            );
        }

        return $candidates;
    }

    /**
     * The players a clue may name, from the spells at one national team: popular enough, with one spell at it only
     * (the caps of one of several are not the player's total), ended, not too long to be true, with at least one cap.
     *
     * @param  Collection<int, Spell>  $spells
     * @param  list<string>  $tags  the national team and its nation
     * @return list<array{text: string, qid: string, year: int, sitelinks: int, sources: list<array{url: string, note: string}>, tags: list<string>}>
     */
    private function players(Collection $spells, int $minPlayer, array $tags): array
    {
        $players = [];

        foreach ($spells->groupBy('person_id') as $own) {
            $spell = $own->first();

            if ($own->count() !== 1 || $spell === null || $spell->ended_year === null || ($spell->league_apps ?? 0) < 1
                || $spell->confirmation === Confirmation::Conflicting || PersonClues::tooLong($spell)) {
                continue;
            }

            $person = $spell->person->entity;
            $sources = self::rowSources($spell, 'P54', 'spell');

            if ($person->wikidata_qid === null || $sources === [] || ! StepDifficulty::eligible($this->sitelinks->of($person->wikidata_qid), $minPlayer)) {
                continue;
            }

            $caps = number_format($spell->league_apps).($spell->league_apps === 1 ? ' cap' : ' caps');
            $players[] = [
                'text' => "{$person->name} won $caps for them", 'qid' => $person->wikidata_qid, 'year' => $spell->ended_year,
                'sitelinks' => $this->sitelinks->of($person->wikidata_qid), 'sources' => $sources, 'tags' => $tags,
            ];
        }

        return $players;
    }

    /**
     * @param  list<array{text: string, qid: string, year: int, sitelinks: int, sources: list<array{url: string, note: string}>, tags: list<string>}>  $players
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function playerClues(array $players, string $type, int $rank): array
    {
        return array_map(fn (array $player): array => [
            'clue' => new Clue($type, $rank, $player['text'], $player['sitelinks'], $player['sources'], $player['tags']),
            'qid' => $player['qid'],
            'year' => $player['year'],
        ], $players);
    }

    /**
     * A clue naming an edition, or null when the edition has not ended or nothing can be cited.
     *
     * @param  list<array{url: string, note: string}>  $sources
     * @return array{clue: Clue, qid: string, year: int}|null
     */
    private function edition(Edition $edition, string $type, int $rank, string $verb, array $sources, ?int $asOfYear): ?array
    {
        $competition = $edition->competition->entity;
        $qid = $edition->entity->wikidata_qid;

        if ($qid === null || $competition->wikidata_qid === null || $sources === [] || ! self::isClosed($edition, $asOfYear)) {
            return null;
        }

        $text = "$verb {$edition->season} {$competition->name}";

        return [
            'clue' => new Clue($type, $rank, $text, $this->sitelinks->of($qid), $sources, [$competition->wikidata_qid]),
            'qid' => $qid,
            'year' => $edition->first_year,
        ];
    }

    /**
     * @param  Collection<int, Club>  $clubs
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function clubClues(Collection $clubs): array
    {
        $options = [];

        foreach ($clubs as $club) {
            $qid = $club->entity->wikidata_qid;

            if ($qid !== null) {
                $source = $this->sources->forColumn($qid, 'P159, P131, P17');
                $options[] = [
                    'clue' => new Clue('club', 5, "Home of {$club->entity->name}", $this->sitelinks->of($qid), [$source], [$qid]),
                    'qid' => $qid,
                    'year' => 0,
                ];
            }
        }

        return $options;
    }
}
