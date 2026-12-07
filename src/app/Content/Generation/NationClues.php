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
use App\Models\Shootout;
use App\Models\Spell;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * The Step by Step candidates of the nations whose men's national team reaches the popularity threshold, with every
 * clue the synced catalogue gives about that team and its nation. No clue comes from a conflicting row, from a spell
 * without an end year or from an edition that did not end before the as-of year.
 *
 * The ladder, hardest first (type, rank): stage 1, shootout 2, result 3, exit 4, host 5, final 6, honour 7,
 * confederation 8, scorer 9, club 10, caps 11, fifa_code 12. A builder offers at most one clue of each type. The
 * clues that name an edition (stage to honour) each take a different edition and a different opponent: in rank order
 * every type takes the least known usable one that no harder type took (honour: the best known), and the clue that
 * names a player never is the one of the caps player. The edition clues, and only they, carry the `match` of
 * FirstClueCounter; the clues that name a person, a club or nothing never open a puzzle.
 *
 * - stage: a final or semi-final of an edition the team did not win (`edition_teams.stage`); exit: a quarter-final,
 *   round of 16 or group stage exit of an edition it did not win.
 * - shootout: a penalty shoot-out it won at an edition (a `shootouts` row, the opponent a national team of a nation).
 * - result: its widest win in a closed, undisputed edition (the larger goal margin, then the more goals, then the
 *   earlier day, then the source reference); a draw, a defeat, a conflicting match, a match outside an edition and a
 *   match without a citable source give none.
 * - host: an edition whose `host_nation_id` is the nation. final: the final (matches.round 'Final') it won or lost,
 *   its winner the side with more goals, else more penalties, else its shootouts row; no winner, no clue.
 * - honour: the best known edition it won, its winner undisputed.
 * - confederation: left out when every edition clue names an edition of a competition only that confederation's
 *   members play (the Euro for UEFA): then it says what the clues already do.
 *
 * The static helpers are the rules this builder shares with ClubClues, StadiumClues and CompetitionClues.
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
    public static function rowSources(Spell|Honour|EditionTeam|ClubStadium|Edition $row, string $property, string $what): array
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
        $nationIds = array_map(fn (NationalTeam $team): ?int => $team->nation_id, $teams);
        $relations = ['edition.entity', 'edition.competition.entity'];

        $spells = Spell::query()
            ->whereIn('team_id', $teamIds)->where('team_kind', EntityKind::NationalTeam)->where('role', SpellRole::Player)
            ->with('person.entity')->get()->groupBy('team_id');
        $honours = Honour::query()->whereIn('winner_id', $teamIds)->with($relations)->get()->groupBy('winner_id');
        $appearances = EditionTeam::query()->whereIn('team_id', $teamIds)->with($relations)->get()->groupBy('team_id');
        $hosted = Edition::query()->whereIn('host_nation_id', $nationIds)->with(['entity', 'competition.entity'])->get()->groupBy('host_nation_id');
        $disputed = self::disputedEditions(array_values(array_unique([
            ...$honours->flatten()->pluck('edition_id')->all(),
            ...$appearances->flatten()->pluck('edition_id')->all(),
            ...$hosted->flatten()->pluck('entity_id')->all(),
        ])));
        $clubs = Club::query()->whereIn('nation_id', $nationIds)->with('entity')->get()->groupBy('nation_id');
        $matches = $this->matchOptions($teamIds, $asOfYear);

        $candidates = [];

        foreach ($teams as $team) {
            $nation = $team->nation;

            if ($nation === null) {
                continue;
            }

            $teamQid = (string) $team->entity->wikidata_qid;
            $qid = (string) $nation->entity->wikidata_qid;
            $players = $this->players($spells->get($team->entity_id, new Collection), $minPlayer, [$teamQid, $qid]);
            $mine = $matches[$team->entity_id] ?? [];
            $won = [];
            $honourOptions = [];
            $stageOptions = [];
            $exitOptions = [];
            $hostOptions = [];

            foreach ($honours->get($team->entity_id, new Collection) as $honour) {
                $won[$honour->edition_id] = true;

                if (! isset($disputed[$honour->edition_id])) {
                    $honourOptions[] = $this->edition($honour->edition, 'honour', 'Won the', self::rowSources($honour, 'P1346', 'winner'), $asOfYear, ['rule' => 'honour']);
                }
            }

            foreach ($appearances->get($team->entity_id, new Collection) as $appearance) {
                if (isset($won[$appearance->edition_id]) || isset($disputed[$appearance->edition_id]) || $appearance->confirmation === Confirmation::Conflicting) {
                    continue;
                }

                $sources = self::rowSources($appearance, 'P1923', 'team');

                if (in_array($appearance->stage, [Stage::Final, Stage::SemiFinal], true)) {
                    $verb = $appearance->stage === Stage::Final ? 'Reached the final of the' : 'Reached the semi-finals of the';
                    $stageOptions[] = $this->edition($appearance->edition, 'stage', $verb, $sources, $asOfYear, ['rule' => 'stage', 'stage' => $appearance->stage->value]);
                }

                $out = match ($appearance->stage) {
                    Stage::QuarterFinal => 'Went out in the quarter-finals of the',
                    Stage::RoundOf16 => 'Went out in the round of 16 of the',
                    Stage::Group => 'Went out in the group stage of the',
                    default => null,
                };

                if ($out !== null) {
                    $exitOptions[] = $this->edition($appearance->edition, 'exit', $out, $sources, $asOfYear, ['rule' => 'exit', 'stage' => $appearance->stage->value]);
                }
            }

            foreach ($hosted->get($nation->entity_id, new Collection) as $edition) {
                if ($edition->confirmation !== Confirmation::Conflicting) {
                    $hostOptions[] = $this->edition($edition, 'host', 'Hosted the', self::rowSources($edition, 'P17', 'host'), $asOfYear, ['rule' => 'host']);
                }
            }

            // The caps player first: the scorer is never that person.
            $taken = [];
            $caps = $this->take($this->playerClues($players, 'caps', 11), $taken, most: true);
            $scorer = $this->take($this->scorerClues(array_values(array_filter($players, fn (array $player): bool => $player['goals'] > 0))), $taken);

            // Each type, hardest first, takes an edition and an opponent no harder type took.
            $stage = $this->take(array_values(array_filter($stageOptions)), $taken);
            $shootout = $this->first($mine['shootout'] ?? [], $taken);
            $result = $this->first($mine['result'] ?? [], $taken);
            $exit = $this->take(array_values(array_filter($exitOptions)), $taken);
            $host = $this->take(array_values(array_filter($hostOptions)), $taken);
            $final = $this->first($mine['final'] ?? [], $taken);
            $honour = $this->take(array_values(array_filter($honourOptions)), $taken, most: true);
            $club = $this->take($this->clubClues($clubs->get($nation->entity_id, new Collection)), $taken, most: true);

            $editionClues = [...$stage, ...$shootout, ...$result, ...$exit, ...$host, ...$final, ...$honour];
            $confederation = [];

            // Only members of a confederation play a competition confined to it: when every edition the clues name is
            // such a competition's, "A member of <confederation>" adds nothing.
            if ($nation->confederation !== null && ($editionClues === [] || array_filter(
                $editionClues, fn (Clue $clue): bool => self::confinedTo($clue->tags[0] ?? '') !== $nation->confederation,
            ) !== [])) {
                $confederation[] = new Clue('confederation', 8, "A member of {$nation->confederation->value}", 0, [$this->sources->forColumn($qid, 'P463')], [], 'confederation');
            }

            $clues = [...$stage, ...$shootout, ...$result, ...$exit, ...$host, ...$final, ...$honour, ...$confederation, ...$scorer, ...$club, ...$caps];

            if ($nation->fifa_code !== null) {
                $clues[] = new Clue('fifa_code', 12, "Its FIFA code is {$nation->fifa_code}", 0, [$this->sources->forColumn($qid, 'P3441')], [], 'fifa_code');
            }

            $candidates[] = new StepCandidate(
                'nation', $qid, $nation->entity->name, $team->entity->sitelinks, self::aliases($nation->entity), null, [$teamQid], $clues,
            );
        }

        return $candidates;
    }

    /**
     * The one clue of an option list that names nothing a harder type took: the fewest (or the most) sitelinks first
     * (`pick()`). What it names is added to $taken.
     *
     * @param  list<array{clue: Clue, qid: string, year: int}>  $options
     * @param  list<string>  $taken  the keys the chosen clues name
     * @return list<Clue>
     */
    private function take(array $options, array &$taken, bool $most = false): array
    {
        $free = array_values(array_filter($options, fn (array $option): bool => array_intersect($option['clue']->keys, $taken) === []));
        $clues = self::pick($free, 1, $most);

        foreach ($clues as $clue) {
            array_push($taken, ...$clue->keys);
        }

        return $clues;
    }

    /**
     * The first clue of a list, already in the order they are chosen in, that names nothing a harder type took.
     *
     * @param  list<array{key: list<int|string>, clue: Clue}>  $options
     * @param  list<string>  $taken
     * @return list<Clue>
     */
    private function first(array $options, array &$taken): array
    {
        foreach ($options as $option) {
            if (array_intersect($option['clue']->keys, $taken) === []) {
                array_push($taken, ...$option['clue']->keys);

                return [$option['clue']];
            }
        }

        return [];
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
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function playerClues(array $players, string $type, int $rank): array
    {
        return array_map(fn (array $player): array => [
            'clue' => new Clue($type, $rank, $player['text'], $player['sitelinks'], $player['sources'], $player['tags'], "$type:{$player['qid']}", ["entity:{$player['qid']}"]),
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
                'clue' => new Clue('scorer', 9, "{$player['name']} scored $goals for them", $player['sitelinks'], $player['sources'], $player['tags'], "scorer:{$player['qid']}", ["entity:{$player['qid']}"]),
                'qid' => $player['qid'],
                'year' => $player['year'],
            ];
        }, $players);
    }

    /**
     * What the team's matches at editions give, by team entity id and type (`result`, `final`, `shootout`), each list in
     * the order its clues are chosen in. An edition that is not closed or is disputed, a conflicting match or shootout,
     * an opponent that is no national team of a nation and a match without a citable source give none.
     *
     * - result: a win, the larger goal margin first, then the more goals, then the earlier day, then the source reference.
     * - final: a match of round `Final` with a winner (more goals, else more penalties, else its shootouts row), the
     *   least known edition first.
     * - shootout: a match whose shootouts row names the team the winner, the least known edition first.
     *
     * @param  list<int>  $teamIds  national team entity ids
     * @return array<int, array<string, list<array{key: list<int|string>, clue: Clue}>>>
     */
    private function matchOptions(array $teamIds, ?int $asOfYear): array
    {
        $national = fn (string $side): Closure => fn ($query) => $query->whereIn("{$side}_team_id", $teamIds)->where("{$side}_team_kind", EntityKind::NationalTeam);
        $matches = FootballMatch::query()
            ->whereNotNull('edition_id')
            ->where(fn ($query) => $query->whereNull('confirmation')->orWhere('confirmation', '!=', Confirmation::Conflicting))
            ->where(fn ($query) => $query->where($national('home'))->orWhere($national('away')))
            ->get();

        $editions = Edition::query()->whereIn('entity_id', $matches->pluck('edition_id')->unique()->all())
            ->with(['entity', 'competition.entity'])->get()->keyBy('entity_id');
        $disputed = self::disputedEditions($editions->keys()->all());
        $opponents = Entity::query()
            ->whereIn('id', $matches->flatMap(fn (FootballMatch $match): array => [$match->home_team_id, $match->away_team_id])->unique()->all())
            ->with('nationalTeam.nation.entity')->get()->keyBy('id');
        $shootouts = new Collection;

        foreach (array_chunk($matches->pluck('id')->all(), 1000) as $ids) {
            $shootouts = $shootouts->concat(Shootout::query()->whereIn('match_id', $ids)
                ->where(fn ($query) => $query->whereNull('confirmation')->orWhere('confirmation', '!=', Confirmation::Conflicting))->get());
        }

        $shootouts = $shootouts->keyBy('match_id');
        $options = [];

        foreach ($matches as $match) {
            $edition = $editions->get($match->edition_id);
            $competition = $edition?->competition?->entity;
            $editionQid = $edition?->entity->wikidata_qid;

            if ($edition === null || isset($disputed[$edition->entity_id]) || ! self::isClosed($edition, $asOfYear) || $competition?->wikidata_qid === null || $editionQid === null) {
                continue;
            }

            $shootout = $shootouts->get($match->id);
            $sides = [
                [$match->home_team_id, $match->away_team_id, $match->home_score, $match->away_score, $match->home_pens, $match->away_pens],
                [$match->away_team_id, $match->home_team_id, $match->away_score, $match->home_score, $match->away_pens, $match->home_pens],
            ];

            foreach ($sides as [$team, $other, $for, $against, $pens, $otherPens]) {
                $named = $opponents->get($other)?->nationalTeam?->nation?->entity;

                if (! in_array($team, $teamIds, true) || $named === null || $named->wikidata_qid === null) {
                    continue;
                }

                $opponent = (string) $named->wikidata_qid;
                $sitelinks = $opponents->get($other)->sitelinks ?? 0;
                $keys = ["edition:$editionQid", "entity:$opponent"];
                $at = "{$edition->season} {$competition->name}";
                $tags = [(string) $competition->wikidata_qid];
                $editionKey = [$edition->entity->sitelinks ?? 0, $edition->first_year, $match->source_ref];

                if ($for > $against && ($sources = $this->fileSources($match, 'match')) !== []) {
                    $options[$team]['result'][] = [
                        'key' => [-($for - $against), -($for + $against), $match->played_on->format('Y-m-d'), $match->source_ref],
                        'clue' => new Clue(
                            'result', 3, "Beat {$named->name} $for-$against at the $at", $sitelinks, $sources, $tags, "match:{$match->source_ref}", $keys,
                            ['rule' => 'result', 'edition' => $editionQid, 'opponent' => $opponent, 'for' => $for, 'against' => $against],
                        ),
                    ];
                }

                $shot = $shootout !== null && $shootout->winner_team_kind === EntityKind::NationalTeam && $shootout->winner_team_id === $team;

                if ($shot && ($sources = $this->fileSources($shootout, 'shootout')) !== []) {
                    $options[$team]['shootout'][] = [
                        'key' => $editionKey,
                        'clue' => new Clue(
                            'shootout', 2, "Won a penalty shoot-out against {$named->name} at the $at", $sitelinks, $sources, $tags, "edition:$editionQid", $keys,
                            ['rule' => 'shootout', 'edition' => $editionQid, 'opponent' => $opponent],
                        ),
                    ];
                }

                $won = match (true) {
                    $for !== $against => $for > $against,
                    $pens !== null && $otherPens !== null && $pens !== $otherPens => $pens > $otherPens,
                    $shootout !== null => $shootout->winner_team_id === $team,
                    default => null,
                };

                if ($match->round === 'Final' && $won !== null && ($sources = $this->fileSources($match, 'match')) !== []) {
                    $text = match (true) {
                        ! $won => "Lost the final of the $at to {$named->name}",
                        $for > $against => "Beat {$named->name} $for-$against in the final of the $at",
                        default => "Beat {$named->name} on penalties in the final of the $at",
                    };
                    $options[$team]['final'][] = [
                        'key' => $editionKey,
                        'clue' => new Clue(
                            'final', 6, $text, $sitelinks, $sources, $tags, "edition:$editionQid", $keys,
                            ['rule' => 'final', 'edition' => $editionQid, 'opponent' => $opponent, 'won' => $won ? 1 : 0],
                        ),
                    ];
                }
            }
        }

        foreach ($options as $team => $types) {
            foreach ($types as $type => $list) {
                usort($list, fn (array $a, array $b): int => $a['key'] <=> $b['key']);
                $options[$team][$type] = $list;
            }
        }

        return $options;
    }

    /**
     * The sources of a match or shootout row: its own and, when set, the second one. Empty when no page can be built.
     *
     * @return list<array{url: string, note: string}>
     */
    private function fileSources(FootballMatch|Shootout $row, string $what): array
    {
        $sources = [];

        foreach ([[$row->source, $row->source_ref, $row->retrieved_at], [$row->second_source, $row->second_source_ref, $row->second_retrieved_at]] as [$source, $ref, $retrievedAt]) {
            $built = $source === null ? null : StepSources::forRow($source, $ref, $what, $retrievedAt);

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
     * @param  array<string, int|string>  $match  the rule and its params but the edition
     * @return array{clue: Clue, qid: string, year: int}|null
     */
    private function edition(Edition $edition, string $type, string $verb, array $sources, ?int $asOfYear, array $match): ?array
    {
        $competition = $edition->competition->entity;
        $qid = $edition->entity->wikidata_qid;

        if ($qid === null || $competition->wikidata_qid === null || $sources === [] || ! self::isClosed($edition, $asOfYear)) {
            return null;
        }

        $rank = match ($type) {
            'stage' => 1,
            'exit' => 4,
            'host' => 5,
            default => 7,
        };
        $match = ['rule' => $match['rule'], 'edition' => $qid, ...array_diff_key($match, ['rule' => 1])];

        return [
            'clue' => new Clue($type, $rank, "$verb {$edition->season} {$competition->name}", $edition->entity->sitelinks ?? 0, $sources, [$competition->wikidata_qid], "edition:$qid", ["edition:$qid"], $match),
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
                    'clue' => new Clue('club', 10, "Home of {$club->entity->name}", $club->entity->sitelinks ?? 0, [$source], [$qid], "club:$qid", ["entity:$qid"]),
                    'qid' => $qid,
                    'year' => 0,
                ];
            }
        }

        return $options;
    }
}
