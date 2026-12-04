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
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\Goal;
use App\Models\Honour;
use App\Models\Spell;
use App\Models\Squad;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The clues of the players: every person at or above the player threshold, read from the synced catalogue tables.
 * The ladder, hardest first: a little known club, the birth year, another such club, a shirt number, goals at up to
 * two tournaments, league goals for a club, the position, goals and caps for the national team, the best known club.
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

    private const int GOALKEEPER_GOALS = 5;

    private const int LONGEST_SPELL_YEARS = 30;

    /** The counts candidates() was given. */
    private Sitelinks $sitelinks;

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
    public static function ordered(array $rows, Closure $named, Sitelinks $sitelinks, bool $most = false): array
    {
        $key = function (mixed $row) use ($named, $sitelinks, $most): array {
            [$entity, $year, $tie] = $named($row);
            $count = $sitelinks->of($entity?->wikidata_qid);

            return [$most ? -$count : $count, SnapshotWriter::number($entity?->wikidata_qid), $year ?? PHP_INT_MAX, (string) $tie];
        };

        usort($rows, fn (mixed $a, mixed $b): int => $key($a) <=> $key($b));

        return $rows;
    }

    /**
     * @param  array<string, int>  $minSitelinks  by kind
     * @param  int|null  $asOfYear  edition clues only for editions whose last year is before it; null: none
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear, Sitelinks $sitelinks): array
    {
        $this->sitelinks = $sitelinks;
        $candidates = [];

        Entity::query()
            ->where('kind', EntityKind::Person)
            ->whereIn('wikidata_qid', $sitelinks->atLeast($minSitelinks['player']))
            ->with(['person', 'aliases'])
            ->chunkById(self::CHUNK, function (Collection $people) use (&$candidates, $asOfYear): void {
                $ids = $people->modelKeys();
                $spells = Spell::query()->whereIn('person_id', $ids)->where('role', SpellRole::Player)
                    ->with(['team.nationalTeam.nation.entity'])->get()->groupBy('person_id');
                $squads = Squad::query()->whereIn('person_id', $ids)
                    ->with(['edition.entity', 'edition.competition.entity'])->get()->groupBy('person_id');
                $goals = Goal::query()->whereIn('person_id', $ids)
                    ->whereHas('match', fn (Builder $match) => $match->whereNotNull('edition_id'))
                    ->with(['match.edition.entity', 'match.edition.competition.entity'])->get()->groupBy('person_id');

                foreach ($people as $person) {
                    $candidates[] = $this->candidate(
                        $person,
                        array_values($spells->get($person->id)?->all() ?? []),
                        array_values($squads->get($person->id)?->all() ?? []),
                        array_values($goals->get($person->id)?->all() ?? []),
                        $asOfYear,
                    );
                }
            });

        return self::byQid($candidates);
    }

    // Wikidata holds goal counts that cannot be true, such as 571 goals in 61 games: a doubtful one is not said.
    private static function plausibleGoals(int $goals, ?int $apps, ?Position $position): bool
    {
        return $apps !== null && $goals <= $apps && match ($position) {
            Position::Goalkeeper => $goals <= self::GOALKEEPER_GOALS,
            Position::Defender, Position::Midfielder => 2 * $goals <= $apps,
            default => true,
        };
    }

    /** "1 goal", "1,001 goals". */
    private static function counted(int $count, string $noun): string
    {
        return number_format($count).' '.$noun.($count === 1 ? '' : 's');
    }

    /**
     * @param  list<Spell>  $spells  every player spell of the person
     * @param  list<Squad>  $squads
     * @param  list<Goal>  $goals  the goals in matches of an edition
     */
    private function candidate(Entity $person, array $spells, array $squads, array $goals, ?int $asOfYear): StepCandidate
    {
        $qid = (string) $person->wikidata_qid;
        $born = $person->person?->born_year;
        $usable = array_values(array_filter(self::usableSpells($spells), fn (Spell $spell): bool => self::startsAfterBirth($spell, $born)));
        $spellsAt = array_count_values(array_map(fn (Spell $spell): int => $spell->team_id, $spells));
        $clubs = $this->clubClues(array_values(array_filter($usable, fn (Spell $spell): bool => $spell->team_kind === EntityKind::Club)));
        $national = $this->nationalSpell($usable);
        $nation = $national?->team?->nationalTeam?->nation?->entity;
        $position = $person->person?->position;
        $totals = $national !== null && $spellsAt[$national->team_id] === 1 ? $this->nationalClues($national, $position) : [];

        $clues = [
            $clubs['first_club'],
            $born === null ? null : new Clue('born', 2, "Born in $born", 0, [$this->sources::forColumn($qid, 'P569')], []),
            $clubs['club'],
            $this->shirtClue($squads, $asOfYear),
            ...$this->tournamentClues($goals, $position, $asOfYear),
            $this->leagueGoalsClue($usable, $spellsAt, $position),
            $position === null ? null : new Clue('position', 7, "Played as a {$position->value}", 0, [$this->sources::forColumn($qid, 'P413')], []),
            $totals['nt_goals'] ?? null,
            $totals['caps'] ?? null,
            $clubs['top_club'],
        ];

        return new StepCandidate('player', $qid, $person->name, $this->sitelinks->of($qid), self::aliases($person), $nation?->wikidata_qid, [], array_values(array_filter($clues)));
    }

    /**
     * "Played for" clues of the ended club spells: the best known club, and two other clubs, the least known ones.
     *
     * @param  list<Spell>  $spells  usable club spells
     * @return array{first_club: Clue|null, club: Clue|null, top_club: Clue|null}
     */
    private function clubClues(array $spells): array
    {
        $closed = array_values(array_filter($spells, fn (Spell $spell): bool => $spell->started_year !== null
            && $spell->ended_year !== null
            && $spell->team?->wikidata_qid !== null
            && self::rowSources($this->sources, $spell, 'P54', 'spell') !== []));
        $named = fn (Spell $spell): array => [$spell->team, $spell->started_year, $spell->source_ref];
        $top = self::ordered($closed, $named, $this->sitelinks, most: true)[0] ?? null;
        $others = self::ordered(array_values(array_filter($closed, fn (Spell $spell): bool => $spell->team_id !== $top?->team_id)), $named, $this->sitelinks);
        $first = $others[0] ?? null;
        $next = array_values(array_filter($others, fn (Spell $spell): bool => $spell->team_id !== $first?->team_id))[0] ?? null;

        return [
            'first_club' => $first === null ? null : $this->clubClue('first_club', 1, $first),
            'club' => $next === null ? null : $this->clubClue('club', 3, $next),
            'top_club' => $top === null ? null : $this->clubClue('top_club', 10, $top),
        ];
    }

    private function clubClue(string $type, int $rank, Spell $spell): Clue
    {
        return new Clue(
            $type,
            $rank,
            "Played for {$spell->team?->name} ".self::years($spell),
            $this->sitelinks->of($spell->team?->wikidata_qid),
            self::rowSources($this->sources, $spell, 'P54', 'spell'),
            [(string) $spell->team?->wikidata_qid],
        );
    }

    /**
     * The shirt number at the least known edition that has one.
     *
     * @param  list<Squad>  $squads
     */
    private function shirtClue(array $squads, ?int $asOfYear): ?Clue
    {
        $contradicted = array_map(
            fn (Squad $squad): int => $squad->edition_id,
            array_filter($squads, fn (Squad $squad): bool => $squad->confirmation === Confirmation::Conflicting),
        );
        $numbered = array_values(array_filter($squads, fn (Squad $squad): bool => $squad->shirt_number !== null
            && ! in_array($squad->edition_id, $contradicted, true)
            && $squad->edition !== null
            && $squad->edition->competition?->entity?->wikidata_qid !== null
            && self::ended($squad->edition, $asOfYear)
            && self::rowSources($this->sources, $squad, 'squad', 'squad') !== []));
        $squad = self::ordered($numbered, fn (Squad $squad): array => [$squad->edition?->entity, $squad->edition?->first_year, $squad->source_ref], $this->sitelinks)[0] ?? null;

        if ($squad?->edition === null) {
            return null;
        }

        return new Clue(
            'shirt',
            4,
            "Wore number {$squad->shirt_number} at the ".self::editionName($squad->edition),
            $this->sitelinks->of($squad->edition->entity->wikidata_qid),
            self::rowSources($this->sources, $squad, 'squad', 'squad'),
            [(string) $squad->edition->competition?->entity?->wikidata_qid],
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

            if ($edition === null
                || ($position === Position::Goalkeeper && count($counted) > self::GOALKEEPER_GOALS)
                || array_any($rows, fn (Goal $goal): bool => $goal->confirmation === Confirmation::Conflicting)
                || $edition->competition?->entity?->wikidata_qid === null
                || ! self::ended($edition, $asOfYear)) {
                continue;
            }

            $cited = self::rowSources($this->sources, $counted[0], 'goal', 'goal', count($counted));

            if ($cited !== []) {
                $tallies[] = ['edition' => $edition, 'goals' => count($counted), 'sources' => $cited, 'ref' => $counted[0]->source_ref];
            }
        }

        $tallies = self::ordered($tallies, fn (array $tally): array => [$tally['edition']->entity, $tally['edition']->first_year, $tally['ref']], $this->sitelinks);

        return array_map(fn (array $tally): Clue => new Clue(
            'tournament_goals',
            5,
            'Scored '.self::counted($tally['goals'], 'goal').' at the '.self::editionName($tally['edition']),
            $this->sitelinks->of($tally['edition']->entity->wikidata_qid),
            $tally['sources'],
            [(string) $tally['edition']->competition?->entity?->wikidata_qid],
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
        $spell = self::ordered($scored, fn (Spell $spell): array => [$spell->team, $spell->started_year, $spell->source_ref], $this->sitelinks)[0] ?? null;

        if ($spell === null) {
            return null;
        }

        return new Clue(
            'league_goals',
            6,
            'Scored '.self::counted((int) $spell->league_goals, 'league goal')." for {$spell->team?->name}",
            $this->sitelinks->of($spell->team?->wikidata_qid),
            self::rowSources($this->sources, $spell, 'P54', 'spell'),
            [(string) $spell->team?->wikidata_qid],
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
            $type, $rank, "$text for {$nation->name}", $this->sitelinks->of($team->wikidata_qid), $cited, [$team->wikidata_qid, $nation->wikidata_qid],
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
