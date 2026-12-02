<?php

namespace App\Catalogue;

/**
 * Pairs the facts two sources give about the same thing and classifies each: `confirmed` (the same fact in both),
 * `single` (in one source) or `conflicting` (the same key with other values, or the same team and minute with another
 * scorer: written with the primary source's values, both refs, and a review line). Pure: callers pass the rows of the
 * committed snapshot files; nothing is read or written here.
 *
 * - International matches pair openfootball (only `world_cup` and `euro` rows count) with martj42 on
 *   (date, home QID, away QID), also listed the other way round (the martj42 score is then flipped). The score is
 *   openfootball's `et`, else `score`, against martj42's `score`.
 * - Goals pair within a paired match on (team, scorer QID, base minute, penalty, own_goal). A goal with a null scorer
 *   on either side is never confirmed: the pair is one `single` fact of the openfootball goal (the martj42 row is in
 *   `other`). Goals left over pair on (team, scorer) whatever the minute (confirmed when the minutes agree after adding
 *   the stoppage time, else conflicting), before the pass on (team, minute) with another scorer; and, with a null
 *   scorer on one side, in minute order when both sources have as many goals left for the team.
 * - Shootouts pair on the winner; openfootball's winner is the side with more shootout goals in `pens`.
 * - Season winners pair openfootball's winner (league table position 1 or the final's winner, given as input) with
 *   Wikidata's P1346 on (competition, season).
 *
 * Primary source: openfootball for World Cup and Euro (so for every pair), martj42 for other internationals,
 * Wikidata for winners.
 *
 * @phpstan-type Fact array{type: string, key: string, confirmation: string, source: string, sources: list<string>, refs: list<string>, row: array<string, mixed>, other: ?array<string, mixed>}
 * @phpstan-type ReviewRow array{source: string, ref: string, kind: string, name: string, team: ?string, date: ?string, reason: string, candidates: list<string>}
 */
final class Reconciler
{
    public const string CONFIRMED = 'confirmed';

    public const string SINGLE = 'single';

    public const string CONFLICTING = 'conflicting';

    public const string OPENFOOTBALL = 'openfootball';

    public const string MARTJ42 = 'martj42';

    public const string WIKIDATA = 'wikidata';

    /** The openfootball competitions that are international. */
    public const array INTERNATIONAL_COMPETITIONS = ['world_cup', 'euro'];

    /**
     * @param  list<Fact>  $facts
     * @return array{confirmed: int, single: int, conflicting: int}
     */
    public static function counts(array $facts): array
    {
        $counts = [self::CONFIRMED => 0, self::SINGLE => 0, self::CONFLICTING => 0];

        foreach ($facts as $fact) {
            $counts[$fact['confirmation']]++;
        }

        return $counts;
    }

    /**
     * @param  list<array<string, mixed>>  $openfootballMatches  matches.jsonl rows (other competitions than the international ones are ignored)
     * @param  list<array<string, mixed>>  $openfootballGoals  goals.jsonl rows
     * @param  list<array<string, mixed>>  $martj42Matches  martj42 matches.jsonl rows
     * @param  list<array<string, mixed>>  $martj42Goals  martj42 goals.jsonl rows
     * @param  list<array<string, mixed>>  $martj42Shootouts  martj42 shootouts.jsonl rows
     * @return array{matches: list<Fact>, goals: list<Fact>, shootouts: list<Fact>, review: list<ReviewRow>}
     */
    public function internationals(array $openfootballMatches, array $openfootballGoals, array $martj42Matches, array $martj42Goals, array $martj42Shootouts): array
    {
        $review = [];
        $open = array_values(array_filter($openfootballMatches, fn (array $m): bool => in_array($m['competition'], self::INTERNATIONAL_COMPETITIONS, true)));

        $martjByKey = [];
        foreach ($martj42Matches as $index => $match) {
            $martjByKey[$match['date'].'|'.$match['home'].'|'.$match['away']][] = $index;
        }

        // Pair the matches: openfootball ref => martj42 index
        $pairs = [];
        $usedMartj = [];
        $matches = [];
        $openByRef = [];

        foreach ($open as $match) {
            $openByRef[$match['ref']] = $match;
            $index = null;
            $swapped = false;

            foreach ([[$match['home'], $match['away'], false], [$match['away'], $match['home'], true]] as [$home, $away, $flip]) {
                foreach ($martjByKey[$match['date'].'|'.$home.'|'.$away] ?? [] as $candidate) {
                    if (! isset($usedMartj[$candidate])) {
                        $index = $candidate;
                        $swapped = $flip;

                        break 2;
                    }
                }
            }

            $key = $match['date'].'|'.$match['home'].'|'.$match['away'];

            if ($index === null) {
                $matches[] = $this->fact('match', $key, self::SINGLE, [self::OPENFOOTBALL], [$match['ref']], $match, null);

                continue;
            }

            $usedMartj[$index] = true;
            $pairs[$match['ref']] = $martj42Matches[$index]['ref'];
            $other = $martj42Matches[$index];
            $otherScore = $swapped ? [$other['score'][1], $other['score'][0]] : $other['score'];
            $score = $match['et'] ?? $match['score'];

            if ($score === $otherScore) {
                $matches[] = $this->fact('match', $key, self::CONFIRMED, [self::OPENFOOTBALL, self::MARTJ42], [$match['ref'], $other['ref']], $match, $other);

                continue;
            }

            $matches[] = $this->fact('match', $key, self::CONFLICTING, [self::OPENFOOTBALL, self::MARTJ42], [$match['ref'], $other['ref']], $match, $other);
            $review[] = $this->review(self::OPENFOOTBALL, $match['ref'], 'match', $match['home'].' v '.$match['away'], null, $match['date'], self::CONFLICTING, []);
        }

        foreach ($martj42Matches as $index => $match) {
            if (! isset($usedMartj[$index])) {
                $matches[] = $this->fact('match', $match['date'].'|'.$match['home'].'|'.$match['away'], self::SINGLE, [self::MARTJ42], [$match['ref']], $match, null);
            }
        }

        usort($matches, fn (array $a, array $b): int => [$a['key'], $a['refs'][0]] <=> [$b['key'], $b['refs'][0]]);

        $goals = $this->goals($open, $openfootballGoals, $martj42Matches, $martj42Goals, $pairs, $review);
        $shootouts = $this->shootouts($open, $martj42Matches, $martj42Shootouts, $pairs, $review);

        return ['matches' => $matches, 'goals' => $goals, 'shootouts' => $shootouts, 'review' => $review];
    }

    /**
     * @param  list<array<string, mixed>>  $openfootball  `{competition, season, team, ref}`: the winner by openfootball, the competition named as in editions.jsonl
     * @param  list<array<string, mixed>>  $editions  editions.jsonl rows
     * @return array{facts: list<Fact>, review: list<ReviewRow>}
     */
    public function winners(array $openfootball, array $editions): array
    {
        $facts = [];
        $review = [];
        $wikidata = [];

        foreach ($editions as $edition) {
            if ($edition['winner'] !== null) {
                $wikidata[$edition['competition'].'|'.$edition['season']] = [
                    'competition' => $edition['competition'],
                    'season' => $edition['season'],
                    'team' => $edition['winner']['team'],
                    'ref' => $edition['winner']['ref'],
                ];
            }
        }

        $seen = [];

        foreach ($openfootball as $row) {
            $key = $row['competition'].'|'.$row['season'];
            $seen[$key] = true;
            $theirs = $wikidata[$key] ?? null;

            if ($theirs === null) {
                $facts[] = $this->fact('winner', $key, self::SINGLE, [self::OPENFOOTBALL], [$row['ref']], $row, null);
            } elseif ($theirs['team'] === $row['team']) {
                $facts[] = $this->fact('winner', $key, self::CONFIRMED, [self::WIKIDATA, self::OPENFOOTBALL], [$theirs['ref'], $row['ref']], $theirs, $row);
            } else {
                $facts[] = $this->fact('winner', $key, self::CONFLICTING, [self::WIKIDATA, self::OPENFOOTBALL], [$theirs['ref'], $row['ref']], $theirs, $row);
                $review[] = $this->review(self::WIKIDATA, $theirs['ref'], 'winner', $row['competition'].' '.$row['season'], $theirs['team'], null, self::CONFLICTING, [$theirs['team'], $row['team']]);
            }
        }

        foreach ($wikidata as $key => $row) {
            if (! isset($seen[$key])) {
                $facts[] = $this->fact('winner', $key, self::SINGLE, [self::WIKIDATA], [$row['ref']], $row, null);
            }
        }

        usort($facts, fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return ['facts' => $facts, 'review' => $review];
    }

    /**
     * @param  list<array<string, mixed>>  $open  the international openfootball matches
     * @param  list<array<string, mixed>>  $openGoals
     * @param  list<array<string, mixed>>  $martjMatches
     * @param  list<array<string, mixed>>  $martjGoals
     * @param  array<string, string>  $pairs  openfootball match ref => martj42 match ref
     * @param  list<ReviewRow>  $review
     * @return list<Fact>
     */
    private function goals(array $open, array $openGoals, array $martjMatches, array $martjGoals, array $pairs, array &$review): array
    {
        $facts = [];
        $openByMatch = [];
        foreach ($openGoals as $goal) {
            $openByMatch[$goal['match']][] = $goal;
        }

        $martjByMatch = [];
        foreach ($martjGoals as $goal) {
            $martjByMatch[$goal['match']][] = $goal;
        }

        $handled = [];

        foreach ($open as $match) {
            $o = $openByMatch[$match['ref']] ?? [];
            $paired = $pairs[$match['ref']] ?? null;
            $m = $paired === null ? [] : ($martjByMatch[$paired] ?? []);

            if ($paired !== null) {
                $handled[$paired] = true;
            }

            $prefix = $match['date'].'|'.$match['home'].'|'.$match['away'].'|';
            $facts = [...$facts, ...$this->goalsOfMatch($o, $m, $prefix, $match['date'], $review)];
        }

        // Goals of openfootball matches that are not in the match list at all stay single.
        $knownOpen = array_flip(array_column($open, 'ref'));
        foreach ($openByMatch as $ref => $list) {
            if (! isset($knownOpen[$ref])) {
                foreach ($list as $goal) {
                    $facts[] = $this->fact('goal', $this->goalKey('', $goal), self::SINGLE, [self::OPENFOOTBALL], [$goal['ref']], $goal, null);
                }
            }
        }

        $martjByRef = array_column($martjMatches, null, 'ref');
        foreach ($martjByMatch as $ref => $list) {
            if (isset($handled[$ref])) {
                continue;
            }

            $match = $martjByRef[$ref] ?? null;
            $prefix = $match === null ? '' : $match['date'].'|'.$match['home'].'|'.$match['away'].'|';

            foreach ($list as $goal) {
                $facts[] = $this->fact('goal', $this->goalKey($prefix, $goal), self::SINGLE, [self::MARTJ42], [$goal['ref']], $goal, null);
            }
        }

        return $facts;
    }

    /**
     * @param  list<array<string, mixed>>  $o
     * @param  list<array<string, mixed>>  $m
     * @param  list<ReviewRow>  $review
     * @return list<Fact>
     */
    private function goalsOfMatch(array $o, array $m, string $prefix, string $date, array &$review): array
    {
        /** @var array<int, array{m: int, how: string}> $partner o index => the martj42 goal index and how they relate (confirmed, conflicting or unverified) */
        $partner = [];
        /** @var array<int, true> $taken martj42 goal indexes already paired */
        $taken = [];

        $find = function (callable $same) use ($m, &$taken): ?int {
            foreach ($m as $mi => $candidate) {
                if (! isset($taken[$mi]) && $same($candidate)) {
                    return $mi;
                }
            }

            return null;
        };

        foreach ($o as $oi => $goal) {
            if ($goal['scorer'] === null) {
                continue;
            }

            $mi = $find(fn (array $c): bool => $c['scorer'] !== null
                && $c['team'] === $goal['team'] && $c['scorer'] === $goal['scorer'] && $c['minute'] === $goal['minute']
                && $c['penalty'] === $goal['penalty'] && $c['own_goal'] === $goal['own_goal']);

            if ($mi !== null) {
                $taken[$mi] = true;
                $partner[$oi] = ['m' => $mi, 'how' => self::CONFIRMED];
            }
        }

        foreach ($o as $oi => $goal) {
            if (isset($partner[$oi]) || $goal['scorer'] === null) {
                continue;
            }

            $mi = $find(fn (array $c): bool => $c['scorer'] === $goal['scorer'] && $c['team'] === $goal['team'] && $c['minute'] === $goal['minute']);

            if ($mi !== null) {
                $taken[$mi] = true;
                $partner[$oi] = ['m' => $mi, 'how' => self::CONFLICTING];
            }
        }

        $this->pairSameScorer($o, $m, $partner, $taken);

        foreach ($o as $oi => $goal) {
            if (isset($partner[$oi])) {
                continue;
            }

            $mi = $find(fn (array $c): bool => $c['team'] === $goal['team'] && $c['minute'] === $goal['minute']);

            if ($mi !== null) {
                $taken[$mi] = true;
                $partner[$oi] = ['m' => $mi, 'how' => ($goal['scorer'] === null || $m[$mi]['scorer'] === null) ? 'unverified' : self::CONFLICTING];
            }
        }

        $this->pairUnknownScorers($o, $m, $partner, $taken);

        $facts = [];

        foreach ($o as $oi => $goal) {
            $key = $this->goalKey($prefix, $goal);

            if (! isset($partner[$oi])) {
                $facts[] = $this->fact('goal', $key, self::SINGLE, [self::OPENFOOTBALL], [$goal['ref']], $goal, null);

                continue;
            }

            $other = $m[$partner[$oi]['m']];

            match ($partner[$oi]['how']) {
                self::CONFIRMED => $facts[] = $this->fact('goal', $key, self::CONFIRMED, [self::OPENFOOTBALL, self::MARTJ42], [$goal['ref'], $other['ref']], $goal, $other),
                'unverified' => $facts[] = $this->fact('goal', $key, self::SINGLE, [self::OPENFOOTBALL], [$goal['ref']], $goal, $other),
                default => $this->conflictingGoal($facts, $review, $key, $goal, $other, $date),
            };
        }

        foreach ($m as $mi => $goal) {
            if (! isset($taken[$mi])) {
                $facts[] = $this->fact('goal', $this->goalKey($prefix, $goal), self::SINGLE, [self::MARTJ42], [$goal['ref']], $goal, null);
            }
        }

        return $facts;
    }

    /**
     * Pass 3 of `goalsOfMatch()`: goals of the same team and the same known scorer whose minutes differ (one source
     * counts 90+3 as 93, or the two are a minute apart), so the same goal is not written as two single facts. It runs
     * before the pass on the same minute with another scorer, so a source that is one minute off all match does not
     * pair the wrong two goals. The closest minutes pair first. A minute equal to the other's minute, or to the base
     * minute plus the stoppage time ("90+3" and 93), with the same penalty and own goal flags is `confirmed` (both
     * rows are the same fact, written differently); any other minute is `conflicting`; a martj42 goal without a
     * minute is `unverified` (a single fact of the openfootball goal, the martj42 row in `other`). openfootball stores
     * the base minute and the stoppage time apart, martj42 one number, so "equal after normalising" compares the
     * number with both openfootball readings.
     *
     * @param  list<array<string, mixed>>  $o
     * @param  list<array<string, mixed>>  $m
     * @param  array<int, array{m: int, how: string}>  $partner
     * @param  array<int, true>  $taken
     */
    private function pairSameScorer(array $o, array $m, array &$partner, array &$taken): void
    {
        $candidates = [];

        foreach ($o as $oi => $goal) {
            if (isset($partner[$oi]) || $goal['scorer'] === null) {
                continue;
            }

            foreach ($m as $mi => $other) {
                if (isset($taken[$mi]) || $other['scorer'] !== $goal['scorer'] || $other['team'] !== $goal['team']) {
                    continue;
                }

                $distance = $other['minute'] === null
                    ? PHP_INT_MAX
                    : min(abs($other['minute'] - $goal['minute']), abs($other['minute'] - $goal['minute'] - (int) $goal['stoppage']));
                $candidates[] = [$distance, $oi, $mi];
            }
        }

        usort($candidates, fn (array $a, array $b): int => $a <=> $b);

        foreach ($candidates as [$distance, $oi, $mi]) {
            if (isset($partner[$oi]) || isset($taken[$mi])) {
                continue;
            }

            $taken[$mi] = true;
            $sameFlags = $o[$oi]['penalty'] === $m[$mi]['penalty'] && $o[$oi]['own_goal'] === $m[$mi]['own_goal'];
            $partner[$oi] = ['m' => $mi, 'how' => $m[$mi]['minute'] === null
                ? 'unverified'
                : ($distance === 0 && $sameFlags ? self::CONFIRMED : self::CONFLICTING)];
        }
    }

    /**
     * The last pass of `goalsOfMatch()`: the goals left over for a team where a scorer is unknown on one side of the
     * pair. When both sources have the same number of goals left for that team, they pair in minute order as
     * `unverified` (a single fact of the openfootball goal, the martj42 row in `other`); any other count leaves them
     * single, as there is no way to tell which goal is which.
     *
     * @param  list<array<string, mixed>>  $o
     * @param  list<array<string, mixed>>  $m
     * @param  array<int, array{m: int, how: string}>  $partner
     * @param  array<int, true>  $taken
     */
    private function pairUnknownScorers(array $o, array $m, array &$partner, array &$taken): void
    {
        $left = [];
        foreach ($o as $oi => $goal) {
            if (! isset($partner[$oi])) {
                $left[$goal['team']]['o'][] = $oi;
            }
        }
        foreach ($m as $mi => $goal) {
            if (! isset($taken[$mi])) {
                $left[$goal['team']]['m'][] = $mi;
            }
        }

        foreach ($left as $sides) {
            $os = $sides['o'] ?? [];
            $ms = $sides['m'] ?? [];

            if ($os === [] || count($os) !== count($ms)) {
                continue;
            }

            usort($os, fn (int $a, int $b): int => [$o[$a]['minute'] + (int) $o[$a]['stoppage'], $a] <=> [$o[$b]['minute'] + (int) $o[$b]['stoppage'], $b]);
            usort($ms, fn (int $a, int $b): int => [$m[$a]['minute'] ?? PHP_INT_MAX, $a] <=> [$m[$b]['minute'] ?? PHP_INT_MAX, $b]);

            foreach ($os as $position => $oi) {
                $mi = $ms[$position];

                if ($o[$oi]['scorer'] === null || $m[$mi]['scorer'] === null) {
                    $taken[$mi] = true;
                    $partner[$oi] = ['m' => $mi, 'how' => 'unverified'];
                }
            }
        }
    }

    /**
     * @param  list<Fact>  $facts
     * @param  list<ReviewRow>  $review
     * @param  array<string, mixed>  $goal
     * @param  array<string, mixed>  $other
     */
    private function conflictingGoal(array &$facts, array &$review, string $key, array $goal, array $other, string $date): void
    {
        $facts[] = $this->fact('goal', $key, self::CONFLICTING, [self::OPENFOOTBALL, self::MARTJ42], [$goal['ref'], $other['ref']], $goal, $other);
        $review[] = $this->review(
            self::OPENFOOTBALL, $goal['ref'], 'goal', (string) $goal['scorer_name'], $goal['team'], $date, self::CONFLICTING,
            array_values(array_unique([$goal['scorer'], $other['scorer']])),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $open
     * @param  list<array<string, mixed>>  $martjMatches
     * @param  list<array<string, mixed>>  $martjShootouts
     * @param  array<string, string>  $pairs
     * @param  list<ReviewRow>  $review
     * @return list<Fact>
     */
    private function shootouts(array $open, array $martjMatches, array $martjShootouts, array $pairs, array &$review): array
    {
        $facts = [];
        $byMatch = [];
        foreach ($martjShootouts as $row) {
            $byMatch[$row['match']] = $row;
        }

        $handled = [];

        foreach ($open as $match) {
            if ($match['pens'] === null || $match['pens'][0] === $match['pens'][1]) {
                continue;
            }

            $winner = $match['pens'][0] > $match['pens'][1] ? $match['home'] : $match['away'];
            $row = ['match' => $match['ref'], 'winner' => $winner, 'pens' => $match['pens'], 'ref' => $match['ref']];
            $key = $match['date'].'|'.$match['home'].'|'.$match['away'];
            $theirs = isset($pairs[$match['ref']]) ? ($byMatch[$pairs[$match['ref']]] ?? null) : null;

            if ($theirs === null) {
                $facts[] = $this->fact('shootout', $key, self::SINGLE, [self::OPENFOOTBALL], [$match['ref']], $row, null);

                continue;
            }

            $handled[$theirs['match']] = true;
            $refs = [$match['ref'], $theirs['ref']];

            if ($theirs['winner'] === $winner) {
                $facts[] = $this->fact('shootout', $key, self::CONFIRMED, [self::OPENFOOTBALL, self::MARTJ42], $refs, $row, $theirs);
            } else {
                $facts[] = $this->fact('shootout', $key, self::CONFLICTING, [self::OPENFOOTBALL, self::MARTJ42], $refs, $row, $theirs);
                $review[] = $this->review(self::OPENFOOTBALL, $match['ref'], 'match', $match['home'].' v '.$match['away'], null, $match['date'], self::CONFLICTING, [$winner, $theirs['winner']]);
            }
        }

        $martjByRef = array_column($martjMatches, null, 'ref');

        foreach ($martjShootouts as $row) {
            if (isset($handled[$row['match']])) {
                continue;
            }

            $match = $martjByRef[$row['match']] ?? null;
            $key = $match === null ? $row['match'] : $match['date'].'|'.$match['home'].'|'.$match['away'];
            $facts[] = $this->fact('shootout', $key, self::SINGLE, [self::MARTJ42], [$row['ref']], $row, null);
        }

        usort($facts, fn (array $a, array $b): int => [$a['key'], $a['refs'][0]] <=> [$b['key'], $b['refs'][0]]);

        return $facts;
    }

    /** @param array<string, mixed> $goal */
    private function goalKey(string $prefix, array $goal): string
    {
        return $prefix.implode('|', [$goal['team'], $goal['scorer'] ?? '-', $goal['minute'], (int) $goal['penalty'], (int) $goal['own_goal']]);
    }

    /**
     * @param  list<string>  $sources
     * @param  list<string>  $refs
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $other
     * @return Fact
     */
    private function fact(string $type, string $key, string $confirmation, array $sources, array $refs, array $row, ?array $other): array
    {
        return [
            'type' => $type,
            'key' => $key,
            'confirmation' => $confirmation,
            'source' => $sources[0],
            'sources' => $sources,
            'refs' => $refs,
            'row' => $row,
            'other' => $other,
        ];
    }

    /**
     * @param  list<string>  $candidates
     * @return ReviewRow
     */
    private function review(string $source, string $ref, string $kind, string $name, ?string $team, ?string $date, string $reason, array $candidates): array
    {
        return [
            'source' => $source,
            'ref' => $ref,
            'kind' => $kind,
            'name' => $name,
            'team' => $team,
            'date' => $date,
            'reason' => $reason,
            'candidates' => $candidates,
        ];
    }
}
