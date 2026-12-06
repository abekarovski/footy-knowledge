<?php

namespace App\Content\Generation;

use App\Catalogue\Fetch\Competitions;
use App\Enums\Confederation;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\SpellRole;
use App\Enums\Stage;
use App\Enums\TeamGender;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\FootballMatch;
use App\Models\Honour;
use App\Models\NationalTeam;
use App\Models\Spell;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Step by Step candidates of the nations whose men's national team reaches the popularity threshold, with every
 * clue the synced catalogue gives about that team and its nation. No clue comes from a conflicting row, from a spell
 * without an end year or from an edition that did not end before the as-of year.
 *
 * The ladder, hardest first (type, rank, fact): scorer 1 (`scorer:<person>`), appearance 2 and stage 3
 * (`edition:<edition>`), confederation 4, result 5 (`match:<source ref>`), honour 6 (up to two, `edition:<edition>`),
 * club 7 (`club:<club>`), caps 8 (`caps:<person>`, the best known player) and fifa_code 9. One clue of each type but
 * honour. The scorer is never the caps player, and the stage and appearance clues never name the same edition. The
 * result is the nation's widest win in a closed, undisputed edition (the larger goal margin, then the more goals, then
 * the earlier day, then the source reference), "Beat <opponent> <its goals>-<their goals> at the <edition>"; a draw, a
 * defeat, a conflicting match, a match outside an edition and a match without a citable source give none.
 *
 * The static helpers are the rules this builder shares with StadiumClues and CompetitionClues.
 */
final class NationClues
{
    private const int CHUNK = 100;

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
    public function candidates(array $minSitelinks, ?int $asOfYear): array
    {
        $candidates = [];

        foreach (array_chunk($this->teams($minSitelinks['nation']), self::CHUNK) as $teams) {
            array_push($candidates, ...$this->nations($teams, $minSitelinks['player'], $asOfYear));
        }

        usort($candidates, fn (StepCandidate $a, StepCandidate $b): int => self::number($a->qid) <=> self::number($b->qid));

        return $candidates;
    }

    /**
     * The confederation whose members alone play the competition (by its QID), null for a competition open to every
     * confederation or one that is not national. Of the fixed competitions of `Competitions` that is the UEFA European
     * Championship.
     */
    private static function confinedTo(string $competitionQid): ?Confederation
    {
        return $competitionQid === Competitions::qidOf('euro') ? Confederation::Uefa : null;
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

                    if ($held === null || [$team->entity->sitelinks ?? 0, self::number((string) $held->entity->wikidata_qid)]
                        > [$held->entity->sitelinks ?? 0, self::number($team->entity->wikidata_qid)]) {
                        $teams[$team->nation_id] = $team;
                    }
                }
            });

        return array_values(array_filter($teams, fn (NationalTeam $team): bool => StepDifficulty::eligible($team->entity->sitelinks, $min)));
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

        $results = $this->results($teamIds, $asOfYear);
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
                    $honourOptions[] = $this->edition($honour->edition, 'honour', 6, 'Won the', self::rowSources($honour, 'P1346', 'winner'), $asOfYear);
                }
            }

            $caps = self::pick($this->playerClues($players, 'caps', 8, 'caps'), 1, most: true);
            $capsQid = $caps === [] ? null : mb_substr($caps[0]->fact, mb_strlen('caps:'));
            $scorers = array_values(array_filter($players, fn (array $player): bool => $player['goals'] > 0 && $player['qid'] !== $capsQid));
            $scorer = self::pick($this->scorerClues($scorers), 1);

            $stageOptions = [];
            $appearanceOptions = [];
            $disputedStages = self::disputedEditions($appearances->get($team->entity_id, new Collection)->pluck('edition_id')->all());

            foreach ($appearances->get($team->entity_id, new Collection) as $appearance) {
                if (isset($won[$appearance->edition_id]) || $appearance->confirmation === Confirmation::Conflicting) {
                    continue;
                }

                $appearanceOptions[$appearance->edition_id] = $this->edition($appearance->edition, 'appearance', 2, 'Played at the', self::rowSources($appearance, 'P1923', 'team'), $asOfYear);

                if (in_array($appearance->stage, [Stage::Final, Stage::SemiFinal], true) && ! isset($disputedStages[$appearance->edition_id])) {
                    $verb = $appearance->stage === Stage::Final ? 'Reached the final of the' : 'Reached the semi-finals of the';
                    $stageOptions[] = $this->edition($appearance->edition, 'stage', 3, $verb, self::rowSources($appearance, 'P1923', 'team'), $asOfYear);
                }
            }

            $stage = self::pick(array_values(array_filter($stageOptions)), 1);
            // Appearance and stage state the same fact when they name one edition: the appearance leaves it to the stage.
            // The same goes for the edition of the result clue: a win at an edition says the team played in it.
            $taken = [$stage === [] ? null : $stage[0]->fact, $results[$team->entity_id]['fact'] ?? null];
            $appearanceOptions = array_filter($appearanceOptions, fn (?array $option): bool => $option !== null && ! in_array($option['clue']->fact, $taken, true));

            // Only members of a confederation play a competition confined to it: an appearance there makes "A member of
            // <confederation>" a clue that adds nothing. The appearance names another edition when there is one, else it
            // stays and the confederation clue goes.
            $confined = $nation->confederation === null ? []
                : array_filter($appearanceOptions, fn (array $option): bool => self::confinedTo($option['clue']->tags[0] ?? '') === $nation->confederation);
            $others = array_diff_key($appearanceOptions, $confined);
            $appearance = self::pick(array_values($others !== [] ? $others : $appearanceOptions), 1);

            $clues = [
                ...$scorer,
                ...$appearance,
                ...$stage,
            ];

            if ($nation->confederation !== null && ($confined === [] || $others !== [])) {
                $clues[] = new Clue('confederation', 4, "A member of {$nation->confederation->value}", 0, [$this->sources->forColumn($qid, 'P463')], [], 'confederation');
            }

            array_push($clues, ...(isset($results[$team->entity_id]) ? [$results[$team->entity_id]['clue']] : []));
            array_push($clues, ...self::pick(array_values(array_filter($honourOptions)), 2));
            array_push($clues, ...self::pick($this->clubClues($clubs->get($nation->entity_id, new Collection)), 1, most: true));
            array_push($clues, ...$caps);

            if ($nation->fifa_code !== null) {
                $clues[] = new Clue('fifa_code', 9, "Its FIFA code is {$nation->fifa_code}", 0, [$this->sources->forColumn($qid, 'P3441')], [], 'fifa_code');
            }

            $candidates[] = new StepCandidate(
                'nation', $qid, $nation->entity->name, $team->entity->sitelinks, self::aliases($nation->entity), null, [$teamQid], $clues,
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
     * @return list<array{name: string, text: string, qid: string, year: int, sitelinks: int, sources: list<array{url: string, note: string}>, tags: list<string>, goals: int}>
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

            if ($person->wikidata_qid === null || $sources === [] || ! StepDifficulty::eligible($person->sitelinks, $minPlayer)) {
                continue;
            }

            $caps = number_format($spell->league_apps).($spell->league_apps === 1 ? ' cap' : ' caps');
            $players[] = [
                'name' => $person->name, 'text' => "{$person->name} won $caps for them", 'qid' => $person->wikidata_qid, 'year' => $spell->ended_year,
                'sitelinks' => (int) $person->sitelinks, 'sources' => $sources, 'tags' => $tags, 'goals' => $this->goals($spell),
            ];
        }

        return $players;
    }

    /** The goals of a national team spell, 0 when none are known or the count cannot be true (as PersonClues says it). */
    private function goals(Spell $spell): int
    {
        $goals = (int) $spell->league_goals;

        return $goals > 0 && PersonClues::plausibleGoals($goals, $spell->league_apps, $spell->person->position) ? $goals : 0;
    }

    /**
     * @param  list<array{name: string, text: string, qid: string, year: int, sitelinks: int, sources: list<array{url: string, note: string}>, tags: list<string>, goals: int}>  $players
     * @param  string  $fact  the fact name; the clue states `<fact>:<person QID>`
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function playerClues(array $players, string $type, int $rank, string $fact): array
    {
        return array_map(fn (array $player): array => [
            'clue' => new Clue($type, $rank, $player['text'], $player['sitelinks'], $player['sources'], $player['tags'], "$fact:{$player['qid']}"),
            'qid' => $player['qid'],
            'year' => $player['year'],
        ], $players);
    }

    /**
     * "<Player> scored <n> goals for them" for each player: the goals of the one spell at the team.
     *
     * @param  list<array{name: string, text: string, qid: string, year: int, sitelinks: int, sources: list<array{url: string, note: string}>, tags: list<string>, goals: int}>  $players
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function scorerClues(array $players): array
    {
        return array_map(function (array $player): array {
            $goals = number_format($player['goals']).($player['goals'] === 1 ? ' goal' : ' goals');

            return [
                'clue' => new Clue('scorer', 1, "{$player['name']} scored $goals for them", $player['sitelinks'], $player['sources'], $player['tags'], "scorer:{$player['qid']}"),
                'qid' => $player['qid'],
                'year' => $player['year'],
            ];
        }, $players);
    }

    /**
     * The result clue of each team: its widest win in a closed edition whose winner is not disputed, the larger goal
     * margin first, then the more goals, then the earlier day, then the source reference. A draw, a defeat, a
     * conflicting match and a match outside an edition are none, and so is an opponent that is no national team of a
     * nation or a match without a citable source (the next widest win counts then).
     *
     * @param  list<int>  $teamIds  national team entity ids
     * @return array<int, array{clue: Clue, fact: string}> the clue of a team that has one with the fact `edition:<QID>` of
     *                                                     the edition it names, by team entity id
     */
    private function results(array $teamIds, ?int $asOfYear): array
    {
        $national = fn (string $side): Closure => fn ($query) => $query->whereIn("{$side}_team_id", $teamIds)->where("{$side}_team_kind", EntityKind::NationalTeam);
        $matches = FootballMatch::query()
            ->whereNotNull('edition_id')
            ->where('confirmation', '!=', Confirmation::Conflicting)
            ->where(fn ($query) => $query
                ->where(fn ($home) => $home->where('home_score', '>', DB::raw('away_score'))->where($national('home')))
                ->orWhere(fn ($away) => $away->where('away_score', '>', DB::raw('home_score'))->where($national('away'))))
            ->get();

        $editions = Edition::query()->whereIn('entity_id', $matches->pluck('edition_id')->unique()->all())
            ->with(['entity', 'competition.entity'])->get()->keyBy('entity_id');
        $disputed = self::disputedEditions($editions->keys()->all());
        $opponents = Entity::query()
            ->whereIn('id', $matches->map(fn (FootballMatch $match): int => in_array($match->home_team_id, $teamIds, true) && $match->home_score > $match->away_score
                ? $match->away_team_id : $match->home_team_id)->unique()->all())
            ->with('nationalTeam.nation.entity')->get()->keyBy('id');

        $options = [];

        foreach ($matches as $match) {
            $homeWon = $match->home_score > $match->away_score && in_array($match->home_team_id, $teamIds, true);
            [$team, $other] = $homeWon ? [$match->home_team_id, $match->away_team_id] : [$match->away_team_id, $match->home_team_id];
            [$wins, $losses] = $homeWon ? [$match->home_score, $match->away_score] : [$match->away_score, $match->home_score];
            $edition = $editions->get($match->edition_id);
            $opponent = $opponents->get($other);
            $named = $opponent?->nationalTeam?->nation?->entity;
            $competition = $edition?->competition?->entity;
            $sources = $this->matchSources($match);

            if ($edition === null || isset($disputed[$edition->entity_id]) || ! self::isClosed($edition, $asOfYear) || $opponent === null
                || $named === null || $named->wikidata_qid === null || $competition?->wikidata_qid === null || $sources === []) {
                continue;
            }

            $options[$team][] = [
                'fact' => "edition:{$edition->entity->wikidata_qid}",
                'key' => [-($wins - $losses), -($wins + $losses), $match->played_on->format('Y-m-d'), $match->source_ref],
                'clue' => new Clue(
                    'result', 5, "Beat {$named->name} $wins-$losses at the {$edition->season} {$competition->name}", $opponent->sitelinks ?? 0, $sources,
                    [$competition->wikidata_qid], "match:{$match->source_ref}",
                ),
            ];
        }

        $results = [];

        foreach ($options as $team => $list) {
            usort($list, fn (array $a, array $b): int => $a['key'] <=> $b['key']);
            $results[$team] = ['clue' => $list[0]['clue'], 'fact' => $list[0]['fact']];
        }

        return $results;
    }

    /**
     * The sources of a match row: its own and, when set, the second one. Empty when no page can be built.
     *
     * @return list<array{url: string, note: string}>
     */
    private function matchSources(FootballMatch $match): array
    {
        $sources = [];

        foreach ([[$match->source, $match->source_ref, $match->retrieved_at], [$match->second_source, $match->second_source_ref, $match->second_retrieved_at]] as [$source, $ref, $retrievedAt]) {
            $built = $source === null ? null : StepSources::forRow($source, $ref, 'match', $retrievedAt);

            if ($built !== null) {
                $sources[] = $built;
            }
        }

        return $sources;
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
            'clue' => new Clue($type, $rank, $text, $edition->entity->sitelinks ?? 0, $sources, [$competition->wikidata_qid], "edition:$qid"),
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
                    'clue' => new Clue('club', 7, "Home of {$club->entity->name}", $club->entity->sitelinks ?? 0, [$source], [$qid], "club:$qid"),
                    'qid' => $qid,
                    'year' => 0,
                ];
            }
        }

        return $options;
    }
}
