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
 * with the type and the fact of each clue (a fact is stated once per puzzle, the assembler drops a second one):
 *
 * 1 `born` (`born`), 2 `position` (`position`), 3 `shirt` at the two least known editions (`edition:<QID>`), 4
 * `tournament_goals` at the two least known editions (`edition:<QID>`), 5 `league_goals` for a club (`league_goals:<QID>`),
 * 6 `club`, the three least known clubs but the best known (`club:<QID>`), 8 `nt_goals` (`nt_goals:<team QID>`), 9
 * `caps` (`caps:<team QID>`), 10 `title`, a tournament the national team won with the player in its squad, the best
 * known edition (`title:<edition QID>`), 11 `club`, the best known club (`club:<QID>`).
 *
 * A clue never rests on a conflicting fact or on one a conflicting row contradicts, on a spell that started before
 * the person was born or is longer than anyone's, nor on a fact no source can be cited for, and states no goal count
 * that cannot be true of the player. No auto-increment id decides a choice or a text: ids differ between databases.
 *
 * The static methods are the rules the club builder shares.
 */
final class PersonClues
{
    private const int CHUNK = 500;

    private const int TOURNAMENTS = 2;

    private const int SHIRTS = 2;

    private const int LEAST_KNOWN_CLUBS = 3;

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
                    ->with(['match.edition.entity', 'match.edition.competition.entity'])->get()->groupBy('person_id');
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
        $clubs = $this->clubClues(array_values(array_filter($usable, fn (Spell $spell): bool => $spell->team_kind === EntityKind::Club)));
        $national = $this->nationalSpell($usable);
        $nation = $national?->team?->nationalTeam?->nation?->entity;
        $position = $person->person?->position;
        $totals = $national !== null && $spellsAt[$national->team_id] === 1 ? $this->nationalClues($national, $position) : [];

        $clues = [
            $born === null ? null : new Clue('born', 1, "Born in $born", 0, [$this->sources::forColumn($qid, 'P569')], [], 'born'),
            $position === null ? null : new Clue('position', 2, "Played as a {$position->value}", 0, [$this->sources::forColumn($qid, 'P413')], [], 'position'),
            ...$this->shirtClues($squads, $asOfYear),
            ...$this->tournamentClues($goals, $position, $asOfYear),
            $this->leagueGoalsClue($usable, $spellsAt, $position),
            ...$clubs['club'],
            $totals['nt_goals'] ?? null,
            $totals['caps'] ?? null,
            $this->titleClue($squads, $honours, $disputed, $asOfYear),
            $clubs['best_club'],
        ];

        return new StepCandidate('player', $qid, $person->name, $person->sitelinks, self::aliases($person), $nation?->wikidata_qid, [], array_values(array_filter($clues)));
    }

    /**
     * "Played for" clues of the ended club spells: the three least known clubs but the best known one (rank 6), and the
     * best known club (rank 11).
     *
     * @param  list<Spell>  $spells  usable club spells
     * @return array{club: list<Clue>, best_club: Clue|null}
     */
    private function clubClues(array $spells): array
    {
        $closed = array_values(array_filter($spells, fn (Spell $spell): bool => $spell->started_year !== null
            && $spell->ended_year !== null
            && $spell->team?->wikidata_qid !== null
            && self::rowSources($this->sources, $spell, 'P54', 'spell') !== []));
        $named = fn (Spell $spell): array => [$spell->team, $spell->started_year, $spell->source_ref];
        $best = self::ordered($closed, $named, most: true)[0] ?? null;
        $clubs = [];

        foreach (self::ordered(array_values(array_filter($closed, fn (Spell $spell): bool => $spell->team_id !== $best?->team_id)), $named) as $spell) {
            $clubs[$spell->team_id] ??= $this->clubClue(6, $spell);
        }

        return [
            'club' => array_slice(array_values($clubs), 0, self::LEAST_KNOWN_CLUBS),
            'best_club' => $best === null ? null : $this->clubClue(11, $best),
        ];
    }

    private function clubClue(int $rank, Spell $spell): Clue
    {
        return new Clue(
            'club',
            $rank,
            "Played for {$spell->team?->name} ".self::years($spell),
            $spell->team->sitelinks ?? 0,
            self::rowSources($this->sources, $spell, 'P54', 'spell'),
            [(string) $spell->team?->wikidata_qid],
            "club:{$spell->team?->wikidata_qid}",
        );
    }

    /**
     * The shirt numbers at the two least known editions that have one.
     *
     * @param  list<Squad>  $squads
     * @return list<Clue>
     */
    private function shirtClues(array $squads, ?int $asOfYear): array
    {
        $contradicted = array_map(
            fn (Squad $squad): int => $squad->edition_id,
            array_filter($squads, fn (Squad $squad): bool => $squad->confirmation === Confirmation::Conflicting),
        );
        $numbered = array_values(array_filter($squads, fn (Squad $squad): bool => $squad->shirt_number !== null
            && ! in_array($squad->edition_id, $contradicted, true)
            && $this->usableEdition($squad->edition, $asOfYear)
            && self::rowSources($this->sources, $squad, 'squad', 'squad') !== []));
        $clues = [];

        foreach (self::ordered($numbered, fn (Squad $squad): array => [$squad->edition?->entity, $squad->edition?->first_year, $squad->source_ref]) as $squad) {
            $clues[$squad->edition_id] ??= new Clue(
                'shirt',
                3,
                "Wore number {$squad->shirt_number} at the ".self::editionName($squad->edition),
                $squad->edition->entity->sitelinks ?? 0,
                self::rowSources($this->sources, $squad, 'squad', 'squad'),
                [(string) $squad->edition->competition?->entity?->wikidata_qid],
                "edition:{$squad->edition->entity->wikidata_qid}",
            );
        }

        return array_slice(array_values($clues), 0, self::SHIRTS);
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
     * The tournament the player's national team won with him in its squad, at the best known edition: the squad row of
     * a national team that is the one winner of an ended edition no source disputes, with no conflicting squad row of
     * the player in that edition. Cited by the squad row and the winner row.
     *
     * @param  list<Squad>  $squads
     * @param  SupportCollection<int, Collection<int, Honour>>  $honours  by edition id
     * @param  array<int, true>  $disputed
     */
    private function titleClue(array $squads, SupportCollection $honours, array $disputed, ?int $asOfYear): ?Clue
    {
        $contradicted = array_map(
            fn (Squad $squad): int => $squad->edition_id,
            array_filter($squads, fn (Squad $squad): bool => $squad->confirmation === Confirmation::Conflicting),
        );
        $won = [];

        foreach ($squads as $squad) {
            $winners = $honours->get($squad->edition_id, new Collection);
            $honour = $winners->first();
            $nation = $squad->team?->nationalTeam?->nation?->entity;

            if ($winners->count() !== 1 || $honour?->winner_id !== $squad->team_id
                || $squad->team_kind !== EntityKind::NationalTeam
                || $nation === null
                || isset($disputed[$squad->edition_id])
                || in_array($squad->edition_id, $contradicted, true)
                || ! $this->usableEdition($squad->edition, $asOfYear)) {
                continue;
            }

            $held = self::rowSources($this->sources, $squad, 'squad', 'squad');
            $cited = NationClues::rowSources($honour, 'P1346', 'winner');

            if ($held !== [] && $cited !== []) {
                $won[] = ['squad' => $squad, 'nation' => $nation->name, 'sources' => [...$held, ...$cited]];
            }
        }

        $best = self::ordered($won, fn (array $row): array => [$row['squad']->edition?->entity, $row['squad']->edition?->first_year, $row['squad']->source_ref], most: true)[0] ?? null;

        if ($best === null) {
            return null;
        }

        $edition = $best['squad']->edition;

        return new Clue(
            'title',
            10,
            'Won the '.self::editionName($edition)." with {$best['nation']}",
            $edition->entity->sitelinks ?? 0,
            $best['sources'],
            [(string) $edition->competition?->entity?->wikidata_qid],
            "title:{$edition->entity->wikidata_qid}",
        );
    }

    /**
     * The goals, own goals aside, at the two least known editions the player scored in. A conflicting goal of the
     * player in an edition leaves its count unknown, and a goalkeeper is given no more than a few. The row with the
     * smallest reference is cited.
     *
     * @param  list<Goal>  $goals
     * @return list<Clue>
     */
    private function tournamentClues(array $goals, ?Position $position, ?int $asOfYear): array
    {
        $editions = [];

        foreach ($goals as $goal) {
            $editions[(int) $goal->match?->edition_id][] = $goal;
        }

        $tallies = [];

        foreach ($editions as $rows) {
            $counted = array_values(array_filter($rows, fn (Goal $goal): bool => ! $goal->own_goal));
            usort($counted, fn (Goal $a, Goal $b): int => strcmp($a->source_ref, $b->source_ref));
            $edition = $counted === [] ? null : $counted[0]->match?->edition;

            if (! $this->usableEdition($edition, $asOfYear)
                || ($position === Position::Goalkeeper && count($counted) > self::GOALKEEPER_GOALS)
                || array_any($rows, fn (Goal $goal): bool => $goal->confirmation === Confirmation::Conflicting)) {
                continue;
            }

            $cited = self::rowSources($this->sources, $counted[0], 'goal', 'goal', count($counted));

            if ($cited !== []) {
                $tallies[] = ['edition' => $edition, 'goals' => count($counted), 'sources' => $cited, 'ref' => $counted[0]->source_ref];
            }
        }

        $tallies = self::ordered($tallies, fn (array $tally): array => [$tally['edition']->entity, $tally['edition']->first_year, $tally['ref']]);

        return array_map(fn (array $tally): Clue => new Clue(
            'tournament_goals',
            4,
            'Scored '.self::counted($tally['goals'], 'goal').' at the '.self::editionName($tally['edition']),
            $tally['edition']->entity->sitelinks ?? 0,
            $tally['sources'],
            [(string) $tally['edition']->competition?->entity?->wikidata_qid],
            "edition:{$tally['edition']->entity->wikidata_qid}",
        ), array_slice($tallies, 0, self::TOURNAMENTS));
    }

    /**
     * The league goals of an ended spell that is the only one at its club, the least known club first.
     *
     * @param  list<Spell>  $spells  usable spells
     * @param  array<int, int>  $spellsAt  the number of spells of the person by team
     */
    private function leagueGoalsClue(array $spells, array $spellsAt, ?Position $position): ?Clue
    {
        $scored = array_values(array_filter($spells, fn (Spell $spell): bool => $spell->team_kind === EntityKind::Club
            && $spell->ended_year !== null
            && $spell->league_goals >= 1
            && self::plausibleGoals($spell->league_goals, $spell->league_apps, $position)
            && $spellsAt[$spell->team_id] === 1
            && $spell->team?->wikidata_qid !== null
            && self::rowSources($this->sources, $spell, 'P54', 'spell') !== []));
        $spell = self::ordered($scored, fn (Spell $spell): array => [$spell->team, $spell->started_year, $spell->source_ref])[0] ?? null;

        if ($spell === null) {
            return null;
        }

        return new Clue(
            'league_goals',
            5,
            'Scored '.self::counted((int) $spell->league_goals, 'league goal')." for {$spell->team?->name}",
            $spell->team->sitelinks ?? 0,
            self::rowSources($this->sources, $spell, 'P54', 'spell'),
            [(string) $spell->team?->wikidata_qid],
            "league_goals:{$spell->team?->wikidata_qid}",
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
     * Goals and caps for the national team, from an ended spell that is the only one at the team, so that it holds all
     * of them. The team is named by its nation.
     *
     * @return array{nt_goals?: Clue, caps?: Clue}
     */
    private function nationalClues(Spell $spell, ?Position $position): array
    {
        $team = $spell->team;
        $nation = $team?->nationalTeam?->nation?->entity;
        $cited = self::rowSources($this->sources, $spell, 'P54', 'spell');

        if ($spell->ended_year === null || $team?->wikidata_qid === null || $nation?->wikidata_qid === null || $cited === []) {
            return [];
        }

        $clue = fn (string $type, int $rank, string $text): Clue => new Clue(
            $type, $rank, "$text for {$nation->name}", $team->sitelinks ?? 0, $cited, [$team->wikidata_qid, $nation->wikidata_qid], "$type:{$team->wikidata_qid}",
        );
        $clues = [];

        if ($spell->league_goals >= 1 && self::plausibleGoals($spell->league_goals, $spell->league_apps, $position)) {
            $clues['nt_goals'] = $clue('nt_goals', 8, 'Scored '.self::counted((int) $spell->league_goals, 'goal'));
        }

        if ($spell->league_apps >= 1) {
            $clues['caps'] = $clue('caps', 9, 'Won '.self::counted((int) $spell->league_apps, 'cap'));
        }

        return $clues;
    }
}
