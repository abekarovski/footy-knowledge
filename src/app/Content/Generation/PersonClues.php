<?php

namespace App\Content\Generation;

use App\Catalogue\Fetch\SnapshotWriter;
use App\Catalogue\Season;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\Position;
use App\Enums\SpellRole;
use App\Models\ClubStadium;
use App\Models\Competition;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\FootballMatch;
use App\Models\Goal;
use App\Models\Honour;
use App\Models\Spell;
use App\Models\Squad;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * The clues of the players: every person at or above the player threshold who passes the pool rule of
 * `content.step_by_step.player` (passes()), read from the synced catalogue tables. The ladder, by rank (1 hardest),
 * one clue per type, with the fact each states (a fact is stated once per puzzle), the keys it names (an edition, a
 * club or a nation once per puzzle) and the match FirstClueCounter counts for it:
 *
 * 1 `shirt` "Wore number 6 for Italy at the 2020 UEFA European Championship" (`shirt`, the least known edition with a
 * number), 2 `final_goal` "Scored in the final of the ..." (`final_goal`, the best known edition), 3 `tournament_goals`
 * "Scored 2 goals for Italy at the ..." (`tournament_goals`), 4 `two_clubs` "Played for X and Y in 2012" (`two_clubs`),
 * 5 `club_goals` "Scored 9 league goals for X from 2004 to 2006" (`club_goals`), 6 `club` "Played for X from 2004 to
 * 2006" (`club_spell`), 7 `born`, 8 `position`, 9 `international` "Won 91 caps and scored 27 goals for Italy" (or `caps`
 * without goals that can be true), 10 `title` "Won the 2006 FIFA World Cup with Italy, wearing number 21" (`title`, the best
 * known edition), 11 `best_club` "Played for X from 2004 to 2006" (`club_spell`, the best known club).
 *
 * The nation is named in one clue only: the title, else the shirt, else the tournament goals, else the caps. A club is
 * named in one clue only (the best known club is kept for `best_club`, no `two_clubs` clue names it), and no edition
 * is named twice (the harder clue takes its edition first: the shirt, the final goal, the tournament goals, the title).
 * Shirt, goals and title clues are for national teams.
 *
 * A clue never rests on a conflicting fact or on one a conflicting row contradicts, on a spell that started before
 * the person was born or is longer than anyone's, nor on a fact no source can be cited for, and states no goal count
 * that cannot be true of the player. No auto-increment id decides a choice or a text: ids differ between databases.
 * The builder counts no candidates; the assembler does, through the `match` of a clue.
 *
 * The static methods are the rules the club builder shares.
 */
final class PersonClues
{
    private const int CHUNK = 500;

    private const int GOALKEEPER_GOALS = 5;

    private const int LONGEST_SPELL_YEARS = 30;

    public function __construct(private readonly StepSources $sources) {}

    /**
     * @param  list<StepCandidate>  $candidates
     * @return list<StepCandidate> by QID number
     */
    public static function byQid(array $candidates): array
    {
        usort($candidates, fn (StepCandidate $a, StepCandidate $b): int => SnapshotWriter::number($a->qid) <=> SnapshotWriter::number($b->qid));

        return $candidates;
    }

    /** @return list<string> the stored alias texts of an entity */
    public static function aliases(Entity $entity): array
    {
        $aliases = array_values(array_map(fn (EntityAlias $alias): string => $alias->alias, $entity->aliases->all()));
        sort($aliases, SORT_STRING);

        return $aliases;
    }

    // A longer spell has a wrong year at the source, such as 53 years at Adana Demirspor.
    public static function tooLong(Spell $spell): bool
    {
        return $spell->started_year !== null && $spell->ended_year !== null
            && $spell->ended_year - $spell->started_year > self::LONGEST_SPELL_YEARS;
    }

    /**
     * The spells that may be used: not too long, not conflicting, and not contradicted by a conflicting spell of the
     * same person at the same team whose years reach into theirs.
     *
     * @param  list<Spell>  $spells  every player spell of the persons at the teams concerned
     * @return list<Spell>
     */
    public static function usableSpells(array $spells): array
    {
        $conflicting = [];

        foreach ($spells as $spell) {
            if ($spell->confirmation === Confirmation::Conflicting) {
                $conflicting[$spell->person_id.' '.$spell->team_id][] = $spell;
            }
        }

        return array_values(array_filter($spells, fn (Spell $spell): bool => ! self::tooLong($spell)
            && $spell->confirmation !== Confirmation::Conflicting
            && ! array_any($conflicting[$spell->person_id.' '.$spell->team_id] ?? [], fn (Spell $other): bool => ($other->started_year ?? 0) <= ($spell->ended_year ?? PHP_INT_MAX)
                && ($spell->started_year ?? 0) <= ($other->ended_year ?? PHP_INT_MAX))));
    }

    /** Whether the spell can be the person's: it did not start before the year they were born. */
    public static function startsAfterBirth(Spell $spell, ?int $born): bool
    {
        return $born === null || $spell->started_year === null || $spell->started_year >= $born;
    }

    /** "from 2004 to 2006", or "in 2012" for a spell that started and ended in one year. */
    public static function years(Spell $spell): string
    {
        return $spell->started_year === $spell->ended_year ? "in {$spell->ended_year}" : "from {$spell->started_year} to {$spell->ended_year}";
    }

    /** Whether the edition is over: its last year is before the as-of year. */
    public static function ended(Edition $edition, ?int $asOfYear): bool
    {
        return $asOfYear !== null && Season::years($edition->season)[1] < $asOfYear;
    }

    /** "2016-17 UEFA Champions League". */
    public static function editionName(Edition $edition): string
    {
        return "{$edition->season} {$edition->competition?->entity?->name}";
    }

    /**
     * The sources of a fact row: its source and, when two give the fact, the second one. None when no page can be
     * built for either.
     *
     * @param  string  $wikidata  what a Wikidata row says, for the note
     * @param  string  $github  what a row of a GitHub source says
     * @param  int  $rows  the number of rows a counted clue stands on
     * @return list<array{url: string, note: string}>
     */
    public static function rowSources(
        StepSources $sources,
        Spell|Squad|Goal|Honour|EditionTeam|ClubStadium $row,
        string $wikidata,
        string $github,
        int $rows = 1,
    ): array {
        $cited = [];

        foreach ([[$row->source, $row->source_ref, $row->retrieved_at], [$row->second_source, $row->second_source_ref, $row->second_retrieved_at]] as [$source, $ref, $retrieved]) {
            if ($source !== null) {
                $cited[] = $sources::forRow($source, $ref, $source === FactSource::Wikidata ? $wikidata : $github, $retrieved, $rows);
            }
        }

        return array_values(array_filter($cited));
    }

    /**
     * The rows ordered by the sitelinks of the entity their clue would name, the fewest or the most first; ties go to
     * the lower QID number, then the earlier year, then the tie text.
     *
     * @template TRow
     *
     * @param  list<TRow>  $rows
     * @param  Closure(TRow): array{Entity|null, int|null, string|null}  $named  the entity, the year and the tie text
     * @return list<TRow>
     */
    public static function ordered(array $rows, Closure $named, bool $most = false): array
    {
        $key = function (mixed $row) use ($named, $most): array {
            [$entity, $year, $tie] = $named($row);
            $sitelinks = $entity->sitelinks ?? 0;

            return [$most ? -$sitelinks : $sitelinks, SnapshotWriter::number($entity?->wikidata_qid), $year ?? PHP_INT_MAX, (string) $tie];
        };

        usort($rows, fn (mixed $a, mixed $b): int => $key($a) <=> $key($b));

        return $rows;
    }

    /**
     * Whether a person is a possible answer: they have `any_era_sitelinks` sitelinks or more, or their career reaches
     * `career_from` and they played for a big club or won `min_caps` caps for one national team.
     *
     * @param  int|null  $lastYear  the latest end year of a spell, the start year of an open one; null without a year
     * @param  bool  $bigClub  a spell at a club that played a match of a competition of `club_competition_types`
     * @param  int  $caps  the most caps at one national team
     * @param  array<string, mixed>  $rule  `content.step_by_step.player`
     */
    public static function passes(int $sitelinks, ?int $lastYear, bool $bigClub, int $caps, array $rule): bool
    {
        return $sitelinks >= $rule['any_era_sitelinks']
            || ($lastYear !== null && $lastYear >= $rule['career_from'] && ($bigClub || $caps >= $rule['min_caps']));
    }

    // Wikidata holds goal counts that cannot be true, such as 571 goals in 61 games: a doubtful one is not said.
    public static function plausibleGoals(int $goals, ?int $apps, ?Position $position): bool
    {
        return $apps !== null && $goals <= $apps && match ($position) {
            Position::Goalkeeper => $goals <= self::GOALKEEPER_GOALS,
            Position::Defender, Position::Midfielder => 2 * $goals <= $apps,
            default => true,
        };
    }

    /**
     * @param  array<string, int>  $minSitelinks  by kind
     * @param  int|null  $asOfYear  edition clues only for editions whose last year is before it; null: none
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear): array
    {
        $candidates = [];
        /** @var array{career_from: int, min_caps: int, club_competition_types: list<string>, any_era_sitelinks: int} $rule */
        $rule = config('content.step_by_step.player');

        Entity::query()
            ->where('kind', EntityKind::Person)
            ->whereNotNull('wikidata_qid')
            ->where('sitelinks', '>=', $minSitelinks['player'])
            ->with(['person', 'aliases'])
            ->chunkById(self::CHUNK, function (Collection $people) use (&$candidates, $asOfYear, $rule): void {
                $ids = $people->modelKeys();
                $spells = Spell::query()->whereIn('person_id', $ids)->where('role', SpellRole::Player)
                    ->with(['team.nationalTeam.nation.entity'])->get()->groupBy('person_id');
                $squads = Squad::query()->whereIn('person_id', $ids)
                    ->with(['edition.entity', 'edition.competition.entity', 'team.nationalTeam.nation.entity'])->get()->groupBy('person_id');
                $goals = Goal::query()->whereIn('person_id', $ids)
                    ->whereHas('match', fn (Builder $match) => $match->whereNotNull('edition_id'))
                    ->with(['match.edition.entity', 'match.edition.competition.entity', 'team.nationalTeam.nation.entity'])->get()->groupBy('person_id');
                $editionIds = array_values(array_unique($squads->flatten()->pluck('edition_id')->all()));
                $honours = Honour::query()->whereIn('edition_id', $editionIds)->get()->groupBy('edition_id');
                $disputed = NationClues::disputedEditions($editionIds);

                $usable = [];

                foreach ($people as $person) {
                    $born = $person->person?->born_year;
                    $usable[$person->id] = array_values(array_filter(
                        self::usableSpells(array_values($spells->get($person->id)?->all() ?? [])),
                        fn (Spell $spell): bool => self::startsAfterBirth($spell, $born),
                    ));
                }

                $big = $this->bigClubs(array_values(array_unique(array_map(
                    fn (Spell $spell): int => $spell->team_id,
                    array_filter(array_merge(...array_values($usable)), fn (Spell $spell): bool => $spell->team_kind === EntityKind::Club),
                ))), $rule['club_competition_types']);

                foreach ($people as $person) {
                    $mine = $usable[$person->id];

                    if (! self::passes(
                        (int) $person->sitelinks,
                        self::lastYear($mine),
                        array_any($mine, fn (Spell $spell): bool => $spell->team_kind === EntityKind::Club && isset($big[$spell->team_id])),
                        self::caps($mine),
                        $rule,
                    )) {
                        continue;
                    }

                    $candidates[] = $this->candidate(
                        $person,
                        array_values($spells->get($person->id)?->all() ?? []),
                        $mine,
                        array_values($squads->get($person->id)?->all() ?? []),
                        array_values($goals->get($person->id)?->all() ?? []),
                        $honours,
                        $disputed,
                        $asOfYear,
                    );
                }
            });

        return self::byQid($candidates);
    }

    /**
     * The latest end year of the spells, the start year of one that has not ended.
     *
     * @param  list<Spell>  $spells  usable spells
     */
    private static function lastYear(array $spells): ?int
    {
        $years = array_filter(array_map(fn (Spell $spell): ?int => $spell->ended_year ?? $spell->started_year, $spells), fn (?int $year): bool => $year !== null);

        return $years === [] ? null : max($years);
    }

    /**
     * The most caps at one national team.
     *
     * @param  list<Spell>  $spells  usable spells
     */
    private static function caps(array $spells): int
    {
        return max([0, ...array_map(
            fn (Spell $spell): int => $spell->team_kind === EntityKind::NationalTeam ? (int) $spell->league_apps : 0,
            $spells,
        )]);
    }

    /** "1 goal", "1,001 goals". */
    private static function counted(int $count, string $noun): string
    {
        return number_format($count).' '.$noun.($count === 1 ? '' : 's');
    }

    /**
     * Which of the clubs played a match of a competition of one of the types.
     *
     * @param  list<int>  $clubIds  entity ids
     * @param  list<string>  $types  backed values of CompetitionType
     * @return array<int, true> by club id
     */
    private function bigClubs(array $clubIds, array $types): array
    {
        $big = [];

        if ($clubIds === []) {
            return $big;
        }

        $editions = Edition::query()->select('entity_id')
            ->whereIn('competition_id', Competition::query()->select('entity_id')->whereIn('type', $types));

        foreach (['home', 'away'] as $side) {
            $found = FootballMatch::query()
                ->whereIn("{$side}_team_id", $clubIds)
                ->where("{$side}_team_kind", EntityKind::Club)
                ->whereIn('edition_id', $editions)
                ->distinct()
                ->pluck("{$side}_team_id");

            foreach ($found as $id) {
                $big[(int) $id] = true;
            }
        }

        return $big;
    }

    /**
     * @param  list<Spell>  $spells  every player spell of the person
     * @param  list<Spell>  $usable  the usable spells of the person that did not start before their birth
     * @param  list<Squad>  $squads
     * @param  list<Goal>  $goals  the goals in matches of an edition
     * @param  SupportCollection<int, Collection<int, Honour>>  $honours  the honours of the squads' editions, by edition id
     * @param  array<int, true>  $disputed  the editions whose winner the sources disagree on
     */
    private function candidate(Entity $person, array $spells, array $usable, array $squads, array $goals, SupportCollection $honours, array $disputed, ?int $asOfYear): StepCandidate
    {
        $qid = (string) $person->wikidata_qid;
        $born = $person->person?->born_year;
        $spellsAt = array_count_values(array_map(fn (Spell $spell): int => $spell->team_id, $spells));
        $national = $this->nationalSpell($usable);
        $nation = $national?->team?->nationalTeam?->nation?->entity;
        $position = $person->person?->position;

        // The nation is named once: by the title, else the shirt, else the tournament goals, else the caps. An edition is
        // named once: the harder clue takes its edition first (the shirt, then the final goal, then the tournament goals
        // and the title).
        $final = $this->finalGoalClue($goals, $asOfYear, []);
        $taken = $final->keys ?? [];
        $title = $this->titleClue($squads, $honours, $disputed, $asOfYear, $taken);
        $shirt = null;
        $scored = null;

        if ($title === null) {
            $shirt = $this->shirtClue($squads, $asOfYear);

            if ($shirt !== null) {
                $final = $this->finalGoalClue($goals, $asOfYear, $shirt->keys);
            } else {
                $scored = $this->tournamentGoalsClue($goals, $position, $asOfYear, $taken);
            }
        }

        $named = $title ?? $shirt ?? $scored;
        $international = $named === null && $national !== null ? $this->internationalClue($national, $spellsAt[$national->team_id] ?? 0, $position) : null;
        $clubs = $this->clubClues($usable, $spellsAt, $position);

        $clues = [
            $shirt,
            $final,
            $scored,
            $clubs['two_clubs'],
            $clubs['club_goals'],
            $clubs['club'],
            $born === null ? null : new Clue('born', 7, "Born in $born", 0, [$this->sources::forColumn($qid, 'P569')], [], 'born'),
            $position === null ? null : new Clue('position', 8, "Played as a {$position->value}", 0, [$this->sources::forColumn($qid, 'P413')], [], 'position'),
            $international,
            $title,
            $clubs['best_club'],
        ];

        return new StepCandidate('player', $qid, $person->name, $person->sitelinks, self::aliases($person), $nation?->wikidata_qid, [], array_values(array_filter($clues)));
    }

    /**
     * The club clues, each type at most once and each club in at most one of them. The best known club (the most
     * sitelinks of the closed spells) is kept for `best_club`, the last clue. `two_clubs` takes the least known pair of
     * clubs where one spell ended the year another started; among the pairs the first that leaves clubs for the
     * `club_goals` and `club` clues. `club_goals` is the only spell at its club with a goal count that can be true,
     * `club` the earliest spell at the least known club left.
     *
     * @param  list<Spell>  $spells  usable spells
     * @param  array<int, int>  $spellsAt  the number of spells of the person by team
     * @return array{two_clubs: Clue|null, club_goals: Clue|null, club: Clue|null, best_club: Clue|null}
     */
    private function clubClues(array $spells, array $spellsAt, ?Position $position): array
    {
        $started = array_values(array_filter($spells, fn (Spell $spell): bool => $spell->team_kind === EntityKind::Club
            && $spell->started_year !== null
            && $spell->team?->wikidata_qid !== null
            && self::rowSources($this->sources, $spell, 'P54', 'spell') !== []));
        $closed = array_values(array_filter($started, fn (Spell $spell): bool => $spell->ended_year !== null));
        $named = fn (Spell $spell): array => [$spell->team, $spell->started_year, $spell->source_ref];
        $best = self::ordered($closed, $named, most: true)[0] ?? null;
        $left = fn (array $taken): array => array_values(array_filter($closed, fn (Spell $spell): bool => ! in_array($spell->team_id, $taken, true)));
        $goalsAt = fn (array $taken): ?Spell => self::ordered(array_values(array_filter(
            $left($taken),
            fn (Spell $spell): bool => $spell->league_goals >= 1
                && self::plausibleGoals((int) $spell->league_goals, $spell->league_apps, $position)
                && $spellsAt[$spell->team_id] === 1,
        )), $named)[0] ?? null;
        $plainAt = fn (array $taken): ?Spell => self::ordered($left($taken), $named)[0] ?? null;

        $pair = null;
        $kept = $best === null ? [] : [$best->team_id];
        $fills = -1;

        foreach ($this->pairs($closed, $started, $best?->team_id) as [$first, $second]) {
            $taken = [...$kept, $first->team_id, $second->team_id];
            $goals = $goalsAt($taken);
            $filled = ($goals === null ? 0 : 1) + ($plainAt($goals === null ? $taken : [...$taken, $goals->team_id]) === null ? 0 : 1);

            if ($filled > $fills) {
                [$pair, $fills] = [[$first, $second], $filled];
            }
        }

        $taken = $pair === null ? $kept : [...$kept, $pair[0]->team_id, $pair[1]->team_id];
        $goals = $goalsAt($taken);
        $plain = $plainAt($goals === null ? $taken : [...$taken, $goals->team_id]);

        return [
            'two_clubs' => $pair === null ? null : $this->twoClubsClue($pair[0], $pair[1]),
            'club_goals' => $goals === null ? null : $this->clubClue('club_goals', 5, 'Scored '.self::counted((int) $goals->league_goals, 'league goal').' for '.$goals->team?->name.' '.self::years($goals), $goals, [
                'rule' => 'club_goals', 'club' => (string) $goals->team?->wikidata_qid, 'from' => (int) $goals->started_year, 'to' => (int) $goals->ended_year, 'goals' => (int) $goals->league_goals,
            ]),
            'club' => $plain === null ? null : $this->playedFor('club', 6, $plain),
            'best_club' => $best === null ? null : $this->playedFor('best_club', 11, $best),
        ];
    }

    /**
     * The pairs of spells where the first ended the year the second started, at two clubs and none the kept one, the
     * least known pair first: by the sitelinks of the better known club of the pair (the lower QID number on a tie),
     * then the year and the refs.
     *
     * @param  list<Spell>  $closed  spells with a start and an end year
     * @param  list<Spell>  $started  spells with a start year
     * @return list<array{Spell, Spell}>
     */
    private function pairs(array $closed, array $started, ?int $kept): array
    {
        $pairs = [];

        foreach ($closed as $first) {
            foreach ($started as $second) {
                if ($first->team_id !== $kept && $second->team_id !== $kept && $second->team_id !== $first->team_id && $second->started_year === $first->ended_year) {
                    $pairs[] = [$first, $second];
                }
            }
        }

        $key = function (array $pair): array {
            [$first, $second] = $pair;
            $better = ($first->team->sitelinks ?? 0) >= ($second->team->sitelinks ?? 0) && ($first->team->sitelinks ?? 0) !== ($second->team->sitelinks ?? 0)
                || (($first->team->sitelinks ?? 0) === ($second->team->sitelinks ?? 0) && SnapshotWriter::number($first->team?->wikidata_qid) <= SnapshotWriter::number($second->team?->wikidata_qid))
                ? $first->team : $second->team;

            return [$better->sitelinks ?? 0, SnapshotWriter::number($better?->wikidata_qid), $first->ended_year, $first->source_ref.'|'.$second->source_ref];
        };
        usort($pairs, fn (array $a, array $b): int => $key($a) <=> $key($b));

        return $pairs;
    }

    private function twoClubsClue(Spell $first, Spell $second): Clue
    {
        $better = ($first->team->sitelinks ?? 0) >= ($second->team->sitelinks ?? 0) ? $first->team : $second->team;
        $firstQid = (string) $first->team?->wikidata_qid;
        $secondQid = (string) $second->team?->wikidata_qid;

        return new Clue(
            'two_clubs',
            4,
            "Played for {$first->team?->name} and {$second->team?->name} in {$first->ended_year}",
            $better->sitelinks ?? 0,
            [...self::rowSources($this->sources, $first, 'P54', 'spell'), ...self::rowSources($this->sources, $second, 'P54', 'spell')],
            [$firstQid, $secondQid],
            "two_clubs:$firstQid:$secondQid",
            ["entity:$firstQid", "entity:$secondQid"],
            ['rule' => 'two_clubs', 'first' => $firstQid, 'second' => $secondQid, 'year' => (int) $first->ended_year],
        );
    }

    /** "Played for <club> from <a> to <b>". */
    private function playedFor(string $type, int $rank, Spell $spell): Clue
    {
        return $this->clubClue($type, $rank, "Played for {$spell->team?->name} ".self::years($spell), $spell, [
            'rule' => 'club_spell', 'club' => (string) $spell->team?->wikidata_qid, 'from' => (int) $spell->started_year, 'to' => (int) $spell->ended_year,
        ]);
    }

    /** @param  array<string, int|string>  $match */
    private function clubClue(string $type, int $rank, string $text, Spell $spell, array $match): Clue
    {
        $club = (string) $spell->team?->wikidata_qid;

        return new Clue(
            $type,
            $rank,
            $text,
            $spell->team->sitelinks ?? 0,
            self::rowSources($this->sources, $spell, 'P54', 'spell'),
            [$club],
            "club:$club",
            ["entity:$club"],
            $match,
        );
    }

    /** Whether a clue may name the edition: it ended, and the edition and its competition have a QID. */
    private function usableEdition(?Edition $edition, ?int $asOfYear): bool
    {
        return $edition !== null
            && $edition->entity?->wikidata_qid !== null
            && $edition->competition?->entity?->wikidata_qid !== null
            && self::ended($edition, $asOfYear);
    }

    /**
     * The editions a conflicting squad row of the player is in: no clue rests on a squad of those.
     *
     * @param  list<Squad>  $squads
     * @return list<int>
     */
    private function contradicted(array $squads): array
    {
        return array_values(array_map(
            fn (Squad $squad): int => $squad->edition_id,
            array_filter($squads, fn (Squad $squad): bool => $squad->confirmation === Confirmation::Conflicting),
        ));
    }

    /**
     * The tags of a clue that names a nation at an edition: the competition, the national team and the nation.
     *
     * @return list<string>
     */
    private function nationTags(Edition $edition, Entity $team, Entity $nation): array
    {
        return [(string) $edition->competition?->entity?->wikidata_qid, (string) $team->wikidata_qid, (string) $nation->wikidata_qid];
    }

    /**
     * The shirt number of the national team at the least known edition that has one. The team is named by its nation.
     *
     * @param  list<Squad>  $squads
     */
    private function shirtClue(array $squads, ?int $asOfYear): ?Clue
    {
        $contradicted = $this->contradicted($squads);
        $numbered = array_values(array_filter($squads, fn (Squad $squad): bool => $squad->shirt_number !== null
            && $squad->team_kind === EntityKind::NationalTeam
            && $squad->team?->wikidata_qid !== null
            && $squad->team->nationalTeam?->nation?->entity?->wikidata_qid !== null
            && ! in_array($squad->edition_id, $contradicted, true)
            && $this->usableEdition($squad->edition, $asOfYear)
            && self::rowSources($this->sources, $squad, 'squad', 'squad') !== []));
        $squad = self::ordered($numbered, fn (Squad $squad): array => [$squad->edition?->entity, $squad->edition?->first_year, $squad->source_ref])[0] ?? null;

        if ($squad === null) {
            return null;
        }

        $nation = $squad->team->nationalTeam->nation->entity;
        $edition = $squad->edition;
        $editionQid = (string) $edition->entity->wikidata_qid;

        return new Clue(
            'shirt',
            1,
            "Wore number {$squad->shirt_number} for {$nation->name} at the ".self::editionName($edition),
            $edition->entity->sitelinks ?? 0,
            self::rowSources($this->sources, $squad, 'squad', 'squad'),
            $this->nationTags($edition, $squad->team, $nation),
            "edition:$editionQid",
            ["edition:$editionQid", 'entity:'.$nation->wikidata_qid],
            ['rule' => 'shirt', 'edition' => $editionQid, 'team' => (string) $nation->wikidata_qid, 'number' => (int) $squad->shirt_number],
        );
    }

    /**
     * The tournament the player's national team won with him in its squad, at the best known edition: the squad row of
     * a national team that is the one winner of an ended edition no source disputes, with no conflicting squad row of
     * the player in that edition. Cited by the squad row and the winner row.
     *
     * @param  list<Squad>  $squads
     * @param  SupportCollection<int, Collection<int, Honour>>  $honours  by edition id
     * @param  array<int, true>  $disputed
     * @param  list<string>  $taken  the keys of the clues that came first: no clue names their editions
     */
    private function titleClue(array $squads, SupportCollection $honours, array $disputed, ?int $asOfYear, array $taken): ?Clue
    {
        $contradicted = $this->contradicted($squads);
        $won = [];

        foreach ($squads as $squad) {
            $winners = $honours->get($squad->edition_id, new Collection);
            $honour = $winners->first();
            $nation = $squad->team?->nationalTeam?->nation?->entity;

            if ($winners->count() !== 1 || $honour?->winner_id !== $squad->team_id
                || $squad->team_kind !== EntityKind::NationalTeam
                || $nation?->wikidata_qid === null
                || $squad->team->wikidata_qid === null
                || isset($disputed[$squad->edition_id])
                || in_array($squad->edition_id, $contradicted, true)
                || ! $this->usableEdition($squad->edition, $asOfYear)
                || in_array('edition:'.$squad->edition->entity->wikidata_qid, $taken, true)) {
                continue;
            }

            $held = self::rowSources($this->sources, $squad, 'squad', 'squad');
            $cited = NationClues::rowSources($honour, 'P1346', 'winner');

            if ($held !== [] && $cited !== []) {
                $won[] = ['squad' => $squad, 'nation' => $nation, 'sources' => [...$held, ...$cited]];
            }
        }

        $best = self::ordered($won, fn (array $row): array => [$row['squad']->edition?->entity, $row['squad']->edition?->first_year, $row['squad']->source_ref], most: true)[0] ?? null;

        if ($best === null) {
            return null;
        }

        $edition = $best['squad']->edition;
        $nation = $best['nation'];
        $editionQid = (string) $edition->entity->wikidata_qid;
        $number = $best['squad']->shirt_number;

        return new Clue(
            'title',
            10,
            'Won the '.self::editionName($edition)." with {$nation->name}".($number === null ? '' : ", wearing number $number"),
            $edition->entity->sitelinks ?? 0,
            $best['sources'],
            $this->nationTags($edition, $best['squad']->team, $nation),
            "title:$editionQid",
            ["edition:$editionQid", 'entity:'.$nation->wikidata_qid],
            ['rule' => 'title', 'edition' => $editionQid, 'team' => (string) $nation->wikidata_qid, ...($number === null ? [] : ['number' => (int) $number])],
        );
    }

    /**
     * The goals for a national team, own goals aside, at the least known edition the player scored in. A conflicting
     * goal (or a goal of a conflicting match) of the player in an edition leaves its count unknown, and a goalkeeper is
     * given no more than a few. The row with the smallest reference is cited.
     *
     * @param  list<Goal>  $goals
     * @param  list<string>  $taken  the keys of the clues that came first: no clue names their editions
     */
    private function tournamentGoalsClue(array $goals, ?Position $position, ?int $asOfYear, array $taken): ?Clue
    {
        $editions = [];

        foreach ($goals as $goal) {
            $editions[(int) $goal->match?->edition_id][] = $goal;
        }

        $tallies = [];

        foreach ($editions as $rows) {
            if (array_any($rows, fn (Goal $goal): bool => $this->conflicting($goal))) {
                continue;
            }

            $teams = [];

            foreach ($rows as $goal) {
                if (! $goal->own_goal && $goal->team_kind === EntityKind::NationalTeam) {
                    $teams[$goal->team_id][] = $goal;
                }
            }

            foreach ($teams as $counted) {
                usort($counted, fn (Goal $a, Goal $b): int => strcmp($a->source_ref, $b->source_ref));
                $edition = $counted[0]->match?->edition;
                $nation = $counted[0]->team?->nationalTeam?->nation?->entity;

                if (! $this->usableEdition($edition, $asOfYear)
                    || in_array('edition:'.$edition->entity->wikidata_qid, $taken, true)
                    || $nation?->wikidata_qid === null
                    || $counted[0]->team->wikidata_qid === null
                    || ($position === Position::Goalkeeper && count($counted) > self::GOALKEEPER_GOALS)) {
                    continue;
                }

                $cited = self::rowSources($this->sources, $counted[0], 'goal', 'goal', count($counted));

                if ($cited !== []) {
                    $tallies[] = ['edition' => $edition, 'nation' => $nation, 'team' => $counted[0]->team, 'goals' => count($counted), 'sources' => $cited, 'ref' => $counted[0]->source_ref];
                }
            }
        }

        $tally = self::ordered($tallies, fn (array $tally): array => [$tally['edition']->entity, $tally['edition']->first_year, $tally['ref']])[0] ?? null;

        if ($tally === null) {
            return null;
        }

        $editionQid = (string) $tally['edition']->entity->wikidata_qid;

        return new Clue(
            'tournament_goals',
            3,
            'Scored '.self::counted($tally['goals'], 'goal')." for {$tally['nation']->name} at the ".self::editionName($tally['edition']),
            $tally['edition']->entity->sitelinks ?? 0,
            $tally['sources'],
            $this->nationTags($tally['edition'], $tally['team'], $tally['nation']),
            "edition:$editionQid",
            ["edition:$editionQid", 'entity:'.$tally['nation']->wikidata_qid],
            ['rule' => 'tournament_goals', 'edition' => $editionQid, 'team' => (string) $tally['nation']->wikidata_qid, 'goals' => $tally['goals']],
        );
    }

    /** Whether the goal or its match is conflicting: it supports nothing. */
    private function conflicting(Goal $goal): bool
    {
        return $goal->confirmation === Confirmation::Conflicting || $goal->match?->confirmation === Confirmation::Conflicting;
    }

    /**
     * A goal, own goals aside, in the final of the best known edition the player scored in a final of, an edition no
     * clue of the keys names. A conflicting goal of the player in that final (or a conflicting match) leaves it out.
     *
     * @param  list<Goal>  $goals
     * @param  list<string>  $taken  the keys of the clues that came first: no clue names their editions
     */
    private function finalGoalClue(array $goals, ?int $asOfYear, array $taken): ?Clue
    {
        $finals = [];

        foreach ($goals as $goal) {
            if ($goal->match?->round === 'Final') {
                $finals[(int) $goal->match->edition_id][] = $goal;
            }
        }

        $found = [];

        foreach ($finals as $rows) {
            $counted = array_values(array_filter($rows, fn (Goal $goal): bool => ! $goal->own_goal));
            usort($counted, fn (Goal $a, Goal $b): int => strcmp($a->source_ref, $b->source_ref));
            $edition = $counted === [] ? null : $counted[0]->match?->edition;

            if (! $this->usableEdition($edition, $asOfYear)
                || in_array('edition:'.$edition->entity->wikidata_qid, $taken, true)
                || array_any($rows, fn (Goal $goal): bool => $this->conflicting($goal))) {
                continue;
            }

            $cited = self::rowSources($this->sources, $counted[0], 'goal', 'goal');

            if ($cited !== []) {
                $found[] = ['edition' => $edition, 'sources' => $cited, 'ref' => $counted[0]->source_ref];
            }
        }

        $best = self::ordered($found, fn (array $row): array => [$row['edition']->entity, $row['edition']->first_year, $row['ref']], most: true)[0] ?? null;

        if ($best === null) {
            return null;
        }

        $editionQid = (string) $best['edition']->entity->wikidata_qid;

        return new Clue(
            'final_goal',
            2,
            'Scored in the final of the '.self::editionName($best['edition']),
            $best['edition']->entity->sitelinks ?? 0,
            $best['sources'],
            [(string) $best['edition']->competition?->entity?->wikidata_qid],
            "final_goal:$editionQid",
            ["edition:$editionQid"],
            ['rule' => 'final_goal', 'edition' => $editionQid],
        );
    }

    /**
     * The national team spell with the most caps, on a tie the lower QID number, then the earlier one. It gives the
     * person's nation.
     *
     * @param  list<Spell>  $spells  usable spells
     */
    private function nationalSpell(array $spells): ?Spell
    {
        $national = array_values(array_filter($spells, fn (Spell $spell): bool => $spell->team_kind === EntityKind::NationalTeam));
        $key = fn (Spell $spell): array => [
            -($spell->league_apps ?? -1), SnapshotWriter::number($spell->team?->wikidata_qid), $spell->started_year ?? PHP_INT_MAX, (string) $spell->source_ref,
        ];
        usort($national, fn (Spell $a, Spell $b): int => $key($a) <=> $key($b));

        return $national[0] ?? null;
    }

    /**
     * Caps, and the goals when they can be true, for the national team, from an ended spell that is the only one at the
     * team, so that it holds all of them. The team is named by its nation. Type `international` with the goals, else
     * `caps`.
     *
     * @param  int  $spellsAtTeam  the number of the person's spells at the team
     */
    private function internationalClue(Spell $spell, int $spellsAtTeam, ?Position $position): ?Clue
    {
        $team = $spell->team;
        $nation = $team?->nationalTeam?->nation?->entity;
        $cited = self::rowSources($this->sources, $spell, 'P54', 'spell');

        if ($spellsAtTeam !== 1 || $spell->ended_year === null || $team?->wikidata_qid === null || $nation?->wikidata_qid === null || $cited === [] || $spell->league_apps < 1) {
            return null;
        }

        $goals = $spell->league_goals >= 1 && self::plausibleGoals((int) $spell->league_goals, $spell->league_apps, $position);
        $caps = 'Won '.self::counted((int) $spell->league_apps, 'cap');

        return new Clue(
            $goals ? 'international' : 'caps',
            9,
            $goals ? "$caps and scored ".self::counted((int) $spell->league_goals, 'goal')." for {$nation->name}" : "$caps for {$nation->name}",
            $team->sitelinks ?? 0,
            $cited,
            [$team->wikidata_qid, $nation->wikidata_qid],
            "caps:{$team->wikidata_qid}",
            ["entity:{$nation->wikidata_qid}"],
        );
    }
}
