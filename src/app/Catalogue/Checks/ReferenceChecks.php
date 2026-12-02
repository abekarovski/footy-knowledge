<?php

namespace App\Catalogue\Checks;

use App\Catalogue\Reconciler;

/**
 * The checks the importers must pass before they write a file. Pure: callers pass rows, nothing is read or written.
 *
 * @phpstan-import-type Fact from Reconciler
 * @phpstan-import-type ReviewRow from Reconciler
 */
final class ReferenceChecks
{
    /** The 2015-16 Premier League table by openfootball's team names. */
    public const array PREMIER_LEAGUE_201516 = [
        'Leicester City' => 81,
        'Arsenal FC' => 71,
        'Tottenham Hotspur' => 70,
        'Aston Villa' => 17,
    ];

    public const int WORLD_CUP_2022_GOALS = 172;

    /**
     * How a league ranks teams level on points (checked 2026-12 against the leagues' own articles and the season
     * articles of the seasons in the snapshot, 2010-11 to 2025-26):
     *  - GOAL_DIFFERENCE: overall goal difference, then goals scored (Premier League: "Teams are ranked by total
     *    points, then goal difference, and then goals scored", en.wikipedia.org/wiki/Premier_League, and class_rules of
     *    2015-16 Premier League; Bundesliga and Ligue 1: class_rules "1) points; 2) goal difference; 3) number of goals
     *    scored" of 2012-13 Bundesliga and 2014-15 Ligue 1; the Bundesliga article puts the head-to-head matches after
     *    the overall goal difference, where the season articles name the goals scored: a tie on points and goal
     *    difference is rare and has no order here). Anything still level has no order (a play-off or later
     *    criteria decide, which the data does not have).
     *  - HEAD_TO_HEAD: the matches among the teams level on points first: their points, then their goal difference;
     *    then overall goal difference, then goals scored. La Liga: en.wikipedia.org/wiki/La_Liga "Tie breaker rules"
     *    (RFEF regulation) and class_rules of 2012-13 and 2016-17 La Liga ("1) Points; 2) Head-to-head points; 3)
     *    Head-to-head goal difference; 4) Goal difference; 5) Goals scored"). Serie A: en.wikipedia.org/wiki/Serie_A
     *    "Tiebreaking" (head-to-head points, head-to-head goal difference, goal difference overall, goals scored) and
     *    class_rules of 2013-14 Serie A; from 2022-23 two teams level on points for first place or for 17th are
     *    decided by a play-off match, which is not in the data (see leagueStandings() $playOffPlaces).
     */
    public const string GOAL_DIFFERENCE = 'goal_difference';

    public const string HEAD_TO_HEAD = 'head_to_head';

    /** The leagues of Competitions that break ties on points by head-to-head first; every other league by goal difference. */
    private const array HEAD_TO_HEAD_LEAGUES = ['la_liga', 'serie_a'];

    /**
     * The tie-break of a league by its Competitions key.
     */
    public static function tieBreakOf(string $competition): string
    {
        return in_array($competition, self::HEAD_TO_HEAD_LEAGUES, true) ? self::HEAD_TO_HEAD : self::GOAL_DIFFERENCE;
    }

    /**
     * The table of the matches by source team name: 3 points a win, 1 a draw; matches without a score are skipped.
     * Sorted by points, then by $tieBreak (see GOAL_DIFFERENCE), then name.
     *
     * @param  list<array<string, mixed>>  $matches  raw openfootball match rows (`home_name`, `away_name`, `score`)
     * @return list<array{team: string, played: int, won: int, drawn: int, lost: int, goals_for: int, goals_against: int, points: int}>
     */
    public static function leagueTable(array $matches, string $tieBreak = self::GOAL_DIFFERENCE): array
    {
        return array_map(function (array $row): array {
            unset($row['tied']);

            return $row;
        }, self::leagueStandings($matches, $tieBreak));
    }

    /**
     * leagueTable() with `tied`: true for a team that nothing separates from the team above or below it by the
     * ranking (equal on every criterion), or that is level on points at one of $playOffPlaces (1-based places whose
     * points ties a play-off decides: no order is known).
     *
     * @param  list<array<string, mixed>>  $matches
     * @param  list<int>  $playOffPlaces
     * @return list<array{team: string, played: int, won: int, drawn: int, lost: int, goals_for: int, goals_against: int, points: int, tied: bool}>
     */
    public static function leagueStandings(array $matches, string $tieBreak = self::GOAL_DIFFERENCE, array $playOffPlaces = []): array
    {
        $table = [];

        foreach ($matches as $match) {
            if ($match['score'] === null) {
                continue;
            }

            [$home, $away] = $match['score'];

            foreach ([[$match['home_name'], $home, $away], [$match['away_name'], $away, $home]] as [$team, $for, $against]) {
                $row = $table[$team] ?? ['team' => $team, 'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'goals_for' => 0, 'goals_against' => 0, 'points' => 0];
                $row['played']++;
                $row['goals_for'] += $for;
                $row['goals_against'] += $against;

                if ($for > $against) {
                    $row['won']++;
                    $row['points'] += 3;
                } elseif ($for === $against) {
                    $row['drawn']++;
                    $row['points']++;
                } else {
                    $row['lost']++;
                }

                $table[$team] = $row;
            }
        }

        $headToHead = $tieBreak === self::HEAD_TO_HEAD ? self::headToHead($table, $matches) : [];
        $keys = [];
        foreach ($table as $team => $row) {
            $keys[$team] = [$row['points'], ...($headToHead[$team] ?? [0, 0]), $row['goals_for'] - $row['goals_against'], $row['goals_for']];
        }

        $table = array_values($table);
        usort($table, fn (array $a, array $b): int => $keys[$b['team']] <=> $keys[$a['team']] ?: strcmp($a['team'], $b['team']));

        $pointsAt = array_map(fn (array $row): int => $row['points'], $table);
        $level = array_count_values($pointsAt);
        $playOff = [];
        foreach ($playOffPlaces as $place) {
            if (isset($pointsAt[$place - 1]) && $level[$pointsAt[$place - 1]] > 1) {
                $playOff[$pointsAt[$place - 1]] = true;
            }
        }

        foreach ($table as $index => $row) {
            $same = fn (int $other): bool => isset($table[$other]) && $keys[$table[$other]['team']] === $keys[$row['team']];
            $table[$index]['tied'] = $same($index - 1) || $same($index + 1) || isset($playOff[$row['points']]);
        }

        return $table;
    }

    /**
     * Leicester City 81, Arsenal FC 71, Tottenham Hotspur 70 and Aston Villa 17 from the 2015-16 matches.
     *
     * @param  list<array<string, mixed>>  $matches  the raw openfootball rows of 2015-16/en.1.json
     */
    public static function premierLeague201516(array $matches): CheckResult
    {
        $points = array_column(self::leagueTable($matches), 'points', 'team');
        $passed = true;
        $values = [];
        $lines = [];

        foreach (self::PREMIER_LEAGUE_201516 as $team => $expected) {
            $got = $points[$team] ?? null;
            $values[$team] = $got;
            $passed = $passed && $got === $expected;
            $lines[] = '  '.$team.': '.($got ?? 'missing').' (expected '.$expected.')';
        }

        return new CheckResult($passed, ['2015-16 Premier League table: '.($passed ? 'ok' : 'FAILED'), ...$lines], $values);
    }

    /**
     * World Cup 2022 (owner decision 3): 172 goals in openfootball and 172 in martj42 (the goals of its "FIFA World
     * Cup" matches of 2022), and every one either paired to the same person QID in both sources (a confirmed fact) or
     * on the review list. A goal on the review list never fails it, nor does a goal whose partner in an unconfirmed
     * fact is listed.
     *
     * @param  list<array<string, mixed>>  $openfootballMatches  committed openfootball matches.jsonl rows
     * @param  list<array<string, mixed>>  $openfootballGoals  goals.jsonl rows
     * @param  list<array<string, mixed>>  $martj42Matches  martj42 matches.jsonl rows
     * @param  list<array<string, mixed>>  $martj42Goals  goals.jsonl rows
     * @param  list<Fact>  $goalFacts  `Reconciler::internationals()['goals']`
     * @param  list<ReviewRow>  $review  the review list (its `ref` is what is matched)
     */
    public static function worldCup2022(array $openfootballMatches, array $openfootballGoals, array $martj42Matches, array $martj42Goals, array $goalFacts, array $review): CheckResult
    {
        $openMatches = [];
        foreach ($openfootballMatches as $match) {
            if ($match['competition'] === 'world_cup' && $match['season'] === '2022') {
                $openMatches[$match['ref']] = true;
            }
        }

        $martjMatches = [];
        foreach ($martj42Matches as $match) {
            if ($match['tournament'] === 'FIFA World Cup' && str_starts_with((string) $match['date'], '2022')) {
                $martjMatches[$match['ref']] = true;
            }
        }

        $open = array_values(array_filter($openfootballGoals, fn (array $g): bool => isset($openMatches[$g['match']])));
        $martj = array_values(array_filter($martj42Goals, fn (array $g): bool => isset($martjMatches[$g['match']])));

        $counted = [];
        foreach ([...$open, ...$martj] as $goal) {
            $counted[$goal['ref']] = $goal;
        }

        $listed = array_flip(array_column($review, 'ref'));
        $factOf = [];
        $relevant = [];

        foreach ($goalFacts as $index => $fact) {
            foreach ([$fact['row']['ref'], $fact['other']['ref'] ?? null] as $ref) {
                if ($ref !== null && isset($counted[$ref])) {
                    $factOf[$ref] = $index;
                    $relevant[$index] = true;
                }
            }
        }

        $unlisted = [];
        foreach ($counted as $ref => $goal) {
            $fact = isset($factOf[$ref]) ? $goalFacts[$factOf[$ref]] : null;
            $ok = isset($listed[$ref])
                || ($fact !== null && $fact['confirmation'] === Reconciler::CONFIRMED)
                || ($fact !== null && (isset($listed[$fact['row']['ref']]) || isset($listed[$fact['other']['ref'] ?? ''])));

            if (! $ok) {
                $unlisted[] = $ref;
            }
        }

        $counts = Reconciler::counts(array_map(fn (int $index): array => $goalFacts[$index], array_keys($relevant)));
        $unresolved = count(array_filter($counted, fn (array $goal): bool => $goal['scorer'] === null));
        $expected = self::WORLD_CUP_2022_GOALS;
        $passed = count($open) === $expected && count($martj) === $expected && $unlisted === [];

        $lines = [
            'World Cup 2022 goals: '.($passed ? 'ok' : 'FAILED'),
            '  openfootball: '.count($open).' goals (expected '.$expected.')',
            '  martj42: '.count($martj).' goals (expected '.$expected.')',
            '  confirmed: '.$counts[Reconciler::CONFIRMED].', single: '.$counts[Reconciler::SINGLE].', conflicting: '.$counts[Reconciler::CONFLICTING].', unresolved: '.$unresolved,
        ];

        foreach ($unlisted as $ref) {
            $lines[] = '  not paired and not on the review list: '.$ref;
        }

        return new CheckResult($passed, $lines, [
            'openfootball' => count($open),
            'martj42' => count($martj),
            'confirmed' => $counts[Reconciler::CONFIRMED],
            'single' => $counts[Reconciler::SINGLE],
            'conflicting' => $counts[Reconciler::CONFLICTING],
            'unresolved' => $unresolved,
            'unlisted' => count($unlisted),
        ]);
    }

    /**
     * Per team level on points with another: [points, goal difference] of the matches among the teams on that number
     * of points.
     *
     * @param  array<string, array<string, mixed>>  $table  rows by team
     * @param  list<array<string, mixed>>  $matches
     * @return array<string, array{int, int}>
     */
    private static function headToHead(array $table, array $matches): array
    {
        $group = [];
        foreach ($table as $team => $row) {
            $group[$team] = $row['points'];
        }

        $result = [];
        foreach ($matches as $match) {
            [$home, $away] = [$match['home_name'], $match['away_name']];
            if ($match['score'] === null || $group[$home] !== $group[$away]) {
                continue;
            }

            foreach ([[$home, $match['score'][0], $match['score'][1]], [$away, $match['score'][1], $match['score'][0]]] as [$team, $for, $against]) {
                $result[$team] ??= [0, 0];
                $result[$team][0] += $for > $against ? 3 : ($for === $against ? 1 : 0);
                $result[$team][1] += $for - $against;
            }
        }

        return $result;
    }
}
