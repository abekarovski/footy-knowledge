<?php

namespace App\Catalogue\Identity;

/**
 * Maps the names a source writes to Wikidata QIDs. Pure: callers pass arrays, nothing is read or written here.
 *
 * People and clubs are resolved against an explicit candidate list, by tiers (see NameForms): at each tier one
 * candidate resolves the name, several make it ambiguous, none passes it to the next tier; after the last tier it is
 * unresolved. An override for (source, ref) wins over everything. Countries resolve to a men's national team
 * (withNationalTeams()): a team's own names (rank 1) before the label and aliases of its nation (rank 2), each form
 * also without the team phrase, a trailing parenthetical and a leading "the" or "Republic of"; a dated name of a team
 * replaces its undated own forms of that name; of several teams with the name as their own, the one whose nation
 * carries the name wins when it is the only one. Ambiguous and unresolved names give a `review.jsonl` row (Resolution::reviewRow()) and are
 * never written as a person, club or team.
 *
 * @phpstan-type PersonRow array{qid: string, name?: ?string, born?: ?string, nation?: ?string, position?: ?string, spells: list<array{team: string, start: ?string, end: ?string}>}
 * @phpstan-type Override array{source: string, ref: string, qid: string, evidence?: string}
 * @phpstan-type NationalTeam array{qid: string, name: string, nation: ?string, gender: string}
 * @phpstan-type TeamName array{team: string, name: string, from: ?string, to: ?string}
 */
final class IdentityResolver
{
    /** @var array<string, list<array{name: string, exact: string, squash: string, affix: string}>> */
    private array $forms = [];

    /** @var array<string, string> "source\0ref" => qid */
    private array $overrides = [];

    /** @var array<string, list<array{team: string, from: ?string, to: ?string, rank: int}>> exact form => teams */
    private array $teamsByExact = [];

    /** @var array<string, list<array{team: string, from: ?string, to: ?string, rank: int}>> squashed form => teams */
    private array $teamsBySquash = [];

    /** @var array<string, array<string, true>> exact form => the teams that have a dated name of that form */
    private array $datedByExact = [];

    /** @var array<string, array<string, true>> squashed form => the teams that have a dated name of that form */
    private array $datedBySquash = [];

    /** @var array<string, int>|null token => the number of QIDs with a name that holds it */
    private ?array $tokenQids = null;

    /**
     * @param  array<string, list<string>>  $names  qid => names (en label first, then aliases)
     * @param  list<Override>  $overrides  the rows of identity-overrides.jsonl
     */
    public function __construct(private readonly array $names = [], array $overrides = [])
    {
        foreach ($overrides as $override) {
            $this->overrides[$override['source']."\0".$override['ref']] = $override['qid'];
        }
    }

    /**
     * @param  list<array{qid: string, names: list<string>}>  $nameRows  the rows of names.jsonl plus the candidates' names; rows of one QID are merged
     * @param  list<Override>  $overrides
     */
    public static function fromRows(array $nameRows, array $overrides = []): self
    {
        $names = [];

        foreach ($nameRows as $row) {
            foreach ($row['names'] as $name) {
                $names[$row['qid']][] = $name;
            }
        }

        return new self($names, $overrides);
    }

    /**
     * The people with a spell at `$team` whose years cover `$year` (a null start or end is open on that side), by
     * QID number. A source birth date at day precision keeps only the people born that day (their `born` at day
     * precision); a shorter one filters nothing.
     *
     * @param  list<PersonRow>  $people  the rows of people.jsonl
     * @return list<string>
     */
    public static function candidatesAtTeam(array $people, string $team, int $year, ?string $born = null): array
    {
        $byBirth = $born !== null && mb_strlen($born) === 10;
        $found = [];

        foreach ($people as $person) {
            if ($byBirth && ($person['born'] ?? null) !== $born) {
                continue;
            }

            foreach ($person['spells'] as $spell) {
                if ($spell['team'] === $team && self::coversYear($spell['start'], $spell['end'], $year)) {
                    $found[] = $person['qid'];

                    break;
                }
            }
        }

        return self::sortQids($found);
    }

    /**
     * @param  list<string>  $qids
     * @return list<string> unique, by QID number
     */
    public static function sortQids(array $qids): array
    {
        $qids = array_values(array_unique($qids));
        usort($qids, fn (string $a, string $b): int => (int) mb_substr($a, 1) <=> (int) mb_substr($b, 1) ?: strcmp($a, $b));

        return $qids;
    }

    /**
     * A copy that also knows these overrides.
     *
     * @param  list<Override>  $overrides
     */
    public function withOverrides(array $overrides): self
    {
        $copy = clone $this;

        foreach ($overrides as $override) {
            $copy->overrides[$override['source']."\0".$override['ref']] = $override['qid'];
        }

        return $copy;
    }

    /**
     * A copy that resolves countries to a men's national team. The names of a team (rank 1) are its label, its names
     * (`names`: en label and aliases), their country forms (NameForms::countryForms(): "USA men's national soccer
     * team" is also "USA") and its `team_names` rows; the name of its nation (`nations`: nation QID => name, rank 2)
     * only counts when no team has the name itself, so Algeria is the Algerian team and not also the FLN team. A
     * team_names row with a range counts only when the match date lies in it, and it replaces that team's
     * always valid name of the same form (a "Ireland" valid from 1924 is not also valid before). Rows of a women's
     * team are ignored.
     *
     * @param  list<NationalTeam>  $teams  the rows of national_teams.jsonl
     * @param  array<string, string>  $nations  nation QID => name
     * @param  list<TeamName>  $teamNames  the rows of team_names.jsonl (Wikidata's and martj42's)
     */
    public function withNationalTeams(array $teams, array $nations, array $teamNames): self
    {
        $copy = clone $this;
        $copy->teamsByExact = [];
        $copy->teamsBySquash = [];
        $copy->datedByExact = [];
        $copy->datedBySquash = [];
        $men = [];

        foreach ($teams as $team) {
            if ($team['gender'] !== 'men') {
                continue;
            }

            $men[$team['qid']] = true;
            $copy->indexTeamName($team['qid'], $team['name'], null, null, 1);

            foreach ($this->names[$team['qid']] ?? [] as $name) {
                $copy->indexTeamName($team['qid'], $name, null, null, 1);
            }

            if ($team['nation'] !== null && isset($nations[$team['nation']])) {
                $copy->indexTeamName($team['qid'], $nations[$team['nation']], null, null, 2);
            }
        }

        foreach ($teamNames as $row) {
            if (isset($men[$row['team']])) {
                $copy->indexTeamName($row['team'], $row['name'], $row['from'], $row['to'], 1);
            }
        }

        return $copy;
    }

    /**
     * @param  list<string>  $candidates  QIDs the name may be
     * @param  string|null  $team  the team QID the name played for, only for the review row
     * @param  string|null  $date  the match date, only for the review row
     */
    public function resolvePerson(string $source, string $ref, string $name, array $candidates, ?string $team = null, ?string $date = null): Resolution
    {
        $sourceExact = NameForms::exact($name);
        $sourceSquash = NameForms::squashed($name);

        return $this->byTiers('person', $source, $ref, $name, $team, $date, $candidates, [
            fn (array $c): bool => $c['exact'] === $sourceExact,
            fn (array $c): bool => $c['squash'] === $sourceSquash,
            fn (array $c): bool => NameForms::isSubset($name, $c['name']),
        ]);
    }

    /**
     * Tier 1 exact, tier 2 squashed, tier 3 squashed without a leading or trailing FC, AFC or CF on both sides. A
     * `$loose` call, for a small candidate set such as the teams of one edition, goes on with tier 4 (every token of
     * the source, but FC, AFC and CF, is a token of the club's name or a prefix of one: "Bor. Mönchengladbach") and
     * tier 5 (the source holds every token of one of the club's names: "Stade Rennais FC 1901").
     *
     * @param  list<string>  $candidates  the club QIDs (the P1923 teams of the edition)
     */
    public function resolveClub(string $source, string $ref, string $name, array $candidates, ?string $date = null, bool $loose = false): Resolution
    {
        $sourceExact = NameForms::exact($name);
        $sourceSquash = NameForms::squashed($name);
        $sourceAffix = NameForms::squashedWithoutClubAffix($name);

        $tiers = [
            fn (array $c): bool => $c['exact'] === $sourceExact,
            fn (array $c): bool => $c['squash'] === $sourceSquash,
            fn (array $c): bool => $c['affix'] === $sourceAffix,
        ];

        if ($loose) {
            $tiers[] = fn (array $c): bool => NameForms::isAbbreviationOf($name, $c['name']);
            $tiers[] = fn (array $c): bool => NameForms::containsName($name, $c['name']) && ! $this->isSharedWord($c['name']);
        }

        return $this->byTiers('club', $source, $ref, $name, null, $date, $candidates, $tiers);
    }

    /**
     * A country name to a men's national team (call withNationalTeams() first): tier 1 on the exact form, tier 2 on
     * the squashed form. More than one team is ambiguous. A team_names row with a range counts only when `$date`
     * (a match date) lies in it; a year or month precision end covers that whole year or month.
     */
    public function resolveNationalTeam(string $source, string $ref, string $name, ?string $date): Resolution
    {
        $override = $this->overrides[$source."\0".$ref] ?? null;

        if ($override !== null) {
            return new Resolution(Resolution::RESOLVED, 'national_team', $source, $ref, $name, null, $date, $override, 0);
        }

        $exact = NameForms::exact($name);

        if ($exact !== '') {
            $squashed = NameForms::squashed($name);

            foreach ([1 => [$this->teamsByExact[$exact] ?? [], $this->datedByExact[$exact] ?? []], 2 => [$this->teamsBySquash[$squashed] ?? [], $this->datedBySquash[$squashed] ?? []]] as $tier => [$entries, $dated]) {
                foreach ([1, 2] as $rank) {
                    $teams = [];

                    foreach ($entries as $entry) {
                        if ($entry['rank'] === $rank && self::validOn($entry['from'], $entry['to'], $date) && ! ($entry['from'] === null && $entry['to'] === null && isset($dated[$entry['team']]))) {
                            $teams[$entry['team']] = true;
                        }
                    }

                    $found = self::sortQids(array_keys($teams));

                    if (count($found) > 1 && $rank === 1) {
                        $found = $this->carryingNation($found, $entries, $dated, $date) ?? $found;
                    }

                    if (count($found) === 1) {
                        return new Resolution(Resolution::RESOLVED, 'national_team', $source, $ref, $name, null, $date, $found[0], $tier);
                    }

                    if ($found !== []) {
                        return new Resolution(Resolution::AMBIGUOUS, 'national_team', $source, $ref, $name, null, $date, null, $tier, $found);
                    }
                }
            }
        }

        return new Resolution(Resolution::UNRESOLVED, 'national_team', $source, $ref, $name, null, $date);
    }

    private static function coversYear(?string $start, ?string $end, int $year): bool
    {
        return ($start === null || (int) mb_substr($start, 0, 4) <= $year)
            && ($end === null || (int) mb_substr($end, 0, 4) >= $year);
    }

    /** Whether `$date` lies in the range; a null end is open, a short end covers its whole year or month. */
    private static function validOn(?string $from, ?string $to, ?string $date): bool
    {
        if ($from === null && $to === null) {
            return true;
        }

        if ($date === null) {
            return false;
        }

        $date = self::padStart($date);

        return ($from === null || self::padStart($from) <= $date)
            && ($to === null || $date <= self::padEnd($to));
    }

    private static function padStart(string $date): string
    {
        return match (mb_strlen($date)) {
            4 => $date.'-01-01',
            7 => $date.'-01',
            default => $date,
        };
    }

    private static function padEnd(string $date): string
    {
        return match (mb_strlen($date)) {
            4 => $date.'-12-31',
            7 => $date.'-31',
            default => $date,
        };
    }

    /**
     * Of several teams that list a name among their own, the one whose nation's label or alias is that name, when
     * exactly one: "Russia" is an alias of the Russian Empire team and the nation of the Russian men's team.
     *
     * @param  list<string>  $teams
     * @param  list<array{team: string, rank: int, from: ?string, to: ?string}>  $entries
     * @param  array<string, true>  $dated
     * @return ?list<string>
     */
    private function carryingNation(array $teams, array $entries, array $dated, ?string $date): ?array
    {
        $carrying = [];

        foreach ($entries as $entry) {
            if ($entry['rank'] === 2 && in_array($entry['team'], $teams, true) && self::validOn($entry['from'], $entry['to'], $date)) {
                $carrying[$entry['team']] = true;
            }
        }

        return count($carrying) === 1 ? array_keys($carrying) : null;
    }

    private function indexTeamName(string $team, string $name, ?string $from, ?string $to, int $rank): void
    {
        $entry = ['team' => $team, 'from' => $from, 'to' => $to, 'rank' => $rank];

        foreach (NameForms::countryForms($name) as $form) {
            $exact = NameForms::exact($form);

            if ($exact === '') {
                continue;
            }

            $squashed = NameForms::squashed($form);
            $this->teamsByExact[$exact][] = $entry;
            $this->teamsBySquash[$squashed][] = $entry;

            if ($from !== null || $to !== null) {
                $this->datedByExact[$exact][$team] = true;
                $this->datedBySquash[$squashed][$team] = true;
            }
        }
    }

    /**
     * @param  'person'|'club'  $kind
     * @param  list<string>  $candidates
     * @param  list<callable(array{name: string, exact: string, squash: string, affix: string}): bool>  $tiers
     */
    private function byTiers(string $kind, string $source, string $ref, string $name, ?string $team, ?string $date, array $candidates, array $tiers): Resolution
    {
        $override = $this->overrides[$source."\0".$ref] ?? null;

        if ($override !== null) {
            return new Resolution(Resolution::RESOLVED, $kind, $source, $ref, $name, $team, $date, $override, 0);
        }

        if (NameForms::exact($name) !== '') {
            foreach ($tiers as $index => $matches) {
                $found = [];

                foreach ($candidates as $qid) {
                    foreach ($this->formsOf($qid) as $forms) {
                        if ($matches($forms)) {
                            $found[] = $qid;

                            break;
                        }
                    }
                }

                $found = self::sortQids($found);

                if (count($found) === 1) {
                    return new Resolution(Resolution::RESOLVED, $kind, $source, $ref, $name, $team, $date, $found[0], $index + 1);
                }

                if ($found !== []) {
                    return new Resolution(Resolution::AMBIGUOUS, $kind, $source, $ref, $name, $team, $date, null, $index + 1, $found);
                }
            }
        }

        return new Resolution(Resolution::UNRESOLVED, $kind, $source, $ref, $name, $team, $date);
    }

    /**
     * Whether a name that is one word (the legal forms apart) is a word of the names of more than three QIDs:
     * "Maccabi", "Racing", "Dinamo". Such a name says too little to find a club by it inside a longer source name.
     */
    private function isSharedWord(string $name): bool
    {
        $tokens = array_values(array_diff(NameForms::tokens($name), NameForms::CLUB_FORMS));

        if (count($tokens) !== 1) {
            return false;
        }

        if ($this->tokenQids === null) {
            $this->tokenQids = [];

            foreach ($this->names as $names) {
                $seen = [];

                foreach ($names as $each) {
                    foreach (NameForms::tokens($each) as $token) {
                        $seen[$token] = true;
                    }
                }

                foreach ($seen as $token => $_) {
                    $this->tokenQids[$token] = ($this->tokenQids[$token] ?? 0) + 1;
                }
            }
        }

        return ($this->tokenQids[$tokens[0]] ?? 0) > 3;
    }

    /** @return list<array{name: string, exact: string, squash: string, affix: string}> */
    private function formsOf(string $qid): array
    {
        if (! isset($this->forms[$qid])) {
            $this->forms[$qid] = [];

            foreach ($this->names[$qid] ?? [] as $name) {
                $this->forms[$qid][] = [
                    'name' => $name,
                    'exact' => NameForms::exact($name),
                    'squash' => NameForms::squashed($name),
                    'affix' => NameForms::squashedWithoutClubAffix($name),
                ];
            }
        }

        return $this->forms[$qid];
    }
}
