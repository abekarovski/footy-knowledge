<?php

namespace App\Catalogue\Fetch\Openfootball;

use App\Catalogue\Fetch\GithubFiles;
use RuntimeException;

/**
 * Reads an openfootball/worldcup.json file (`<year>/worldcup-full.json`, and the plainer `worldcup.json`). A pure
 * parser: text in, raw match rows with goals and team names out.
 *
 * A match is `{round, date, team1, team2, score, goals1, goals2, lineup}`. A goal is `{name, minute, penalty?, owngoal?}`
 * and sits in the list of the team it counts for: an own goal is in the list of the benefiting team, so `side` is that
 * team's side. `minute` is a string such as "45", "90+13" or "105+1"; it becomes `minute` (before the `+`) and
 * `stoppage` (after it, null without).
 *
 * `score` is a bare list `[home, away]` (the result after 90 minutes) or `{ft, ht, et, p}`; a match with extra time in
 * `worldcup-full.json` has only `{et}` or `{et, p}`. Then the score after 90 minutes is counted from the goals (a goal
 * up to minute 90, with any stoppage, belongs to the 90 minutes), when the goals add up to the score after extra time,
 * and is null otherwise, unless extra time ended 0-0. The goal lists of every `worldcup-full.json` from 1930 to 2022
 * add up to the score of every match, and the counted 90-minute score equals `ft` of `worldcup.json` wherever that
 * file has one. A match with `status` or without a score (1938 Sweden-Austria, never played) is not a row: `skipped()`
 * lists it, and the goals whose minute is not a number.
 *
 * @phpstan-type Score list{int, int}
 * @phpstan-type Goal array{side: 'home'|'away', name: string, minute: int, stoppage: int|null, penalty: bool, own_goal: bool, ref: string}
 * @phpstan-type MatchRow array{competition: string, season: string, round: string, date: string, home_name: string, away_name: string, score: Score|null, ht: Score|null, et: Score|null, pens: Score|null, ref: string, goals: list<Goal>}
 */
final class WorldCupReader
{
    /**
     * @return list<MatchRow>
     */
    public function parse(string $json, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($json, $season, $repo, $sha, $path)['matches'];
    }

    /**
     * What `parse()` leaves out: matches without a score and goals without a readable minute.
     *
     * @return list<array{ref: string, reason: string}>
     */
    public function skipped(string $json, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($json, $season, $repo, $sha, $path)['skipped'];
    }

    /**
     * The players named in the line-ups of each match (starters and bench), for identity resolution only: nothing of
     * them is stored. One entry per match and side.
     *
     * @return list<array{match: string, side: 'home'|'away', team_name: string, names: list<string>}>
     */
    public function lineups(string $json, string $repo, string $sha, string $path): array
    {
        $lineups = [];
        foreach ($this->matches($json, $repo, $path) as $index => $match) {
            $ref = GithubFiles::pointerRef($repo, $sha, $path, ['matches', $index]);
            foreach ([['home', 'team1', 0], ['away', 'team2', 1]] as [$side, $team, $position]) {
                $lineup = $match['lineup'][$position] ?? null;
                if (! is_array($lineup) || ! is_string($match[$team] ?? null)) {
                    continue;
                }
                $names = [];
                foreach (['starter', 'bench'] as $group) {
                    foreach (is_array($lineup[$group] ?? null) ? $lineup[$group] : [] as $player) {
                        if (is_array($player) && is_string($player['name'] ?? null)) {
                            $names[] = $player['name'];
                        }
                    }
                }
                $lineups[] = ['match' => $ref, 'side' => $side, 'team_name' => $match[$team], 'names' => array_values(array_unique($names))];
            }
        }

        return $lineups;
    }

    /**
     * @return array{matches: list<MatchRow>, skipped: list<array{ref: string, reason: string}>}
     */
    private function scan(string $json, string $season, string $repo, string $sha, string $path): array
    {
        $rows = [];
        $skipped = [];
        foreach ($this->matches($json, $repo, $path) as $index => $match) {
            $ref = GithubFiles::pointerRef($repo, $sha, $path, ['matches', $index]);
            if (! is_string($match['team1'] ?? null) || ! is_string($match['team2'] ?? null) || ! is_string($match['date'] ?? null)) {
                throw new RuntimeException("$ref is not a match with team1, team2 and date.");
            }
            if (isset($match['status'])) {
                $skipped[] = ['ref' => $ref, 'reason' => 'status '.(is_string($match['status']) ? $match['status'] : 'unknown')];

                continue;
            }

            $goals = [];
            foreach ([['home', 'goals1'], ['away', 'goals2']] as [$side, $key]) {
                foreach (is_array($match[$key] ?? null) ? $match[$key] : [] as $goalIndex => $goal) {
                    $goalRef = GithubFiles::pointerRef($repo, $sha, $path, ['matches', $index, $key, $goalIndex]);
                    $minute = is_array($goal) && is_string($goal['minute'] ?? null) ? $goal['minute'] : null;
                    if (! is_string($goal['name'] ?? null) || $minute === null || preg_match('/^(\d+)(?:\+(\d+))?$/D', $minute, $parts) !== 1) {
                        $skipped[] = ['ref' => $goalRef, 'reason' => 'no name or minute'];

                        continue;
                    }
                    $goals[] = [
                        'side' => $side,
                        'name' => $goal['name'],
                        'minute' => (int) $parts[1],
                        'stoppage' => isset($parts[2]) ? (int) $parts[2] : null,
                        'penalty' => ($goal['penalty'] ?? false) === true,
                        'own_goal' => ($goal['owngoal'] ?? false) === true,
                        'ref' => $goalRef,
                    ];
                }
            }

            $score = $match['score'] ?? null;
            $parts = is_array($score) && array_is_list($score) && $score !== [] ? ['ft' => $score] : (is_array($score) ? $score : []);
            $extraTime = $this->pair($parts['et'] ?? null);
            $fullTime = $this->pair($parts['ft'] ?? null) ?? ($extraTime === null ? null : $this->fullTimeFromGoals($extraTime, $goals));
            if ($fullTime === null && $extraTime === null) {
                $skipped[] = ['ref' => $ref, 'reason' => 'no score'];

                continue;
            }

            $rows[] = [
                'competition' => 'world_cup',
                'season' => $season,
                'round' => is_string($match['round'] ?? null) ? $match['round'] : '',
                'date' => $match['date'],
                'home_name' => $match['team1'],
                'away_name' => $match['team2'],
                'score' => $fullTime,
                'ht' => $this->pair($parts['ht'] ?? null),
                'et' => $extraTime,
                'pens' => $this->pair($parts['p'] ?? null),
                'ref' => $ref,
                'goals' => $goals,
            ];
        }

        return ['matches' => $rows, 'skipped' => $skipped];
    }

    /**
     * The score after 90 minutes of a match that went to extra time and has only its extra-time score: the goals up
     * to minute 90, when all the goals add up to the extra-time score; 0-0 after extra time was 0-0 before it.
     *
     * @param  array{int, int}  $extraTime
     * @param  list<array<string, mixed>>  $goals
     * @return array{int, int}|null
     */
    private function fullTimeFromGoals(array $extraTime, array $goals): ?array
    {
        if ($extraTime === [0, 0]) {
            return [0, 0];
        }

        $all = ['home' => 0, 'away' => 0];
        $regular = ['home' => 0, 'away' => 0];
        foreach ($goals as $goal) {
            $all[$goal['side']]++;
            if ($goal['minute'] <= 90) {
                $regular[$goal['side']]++;
            }
        }

        return [$all['home'], $all['away']] === $extraTime ? [$regular['home'], $regular['away']] : null;
    }

    /**
     * @return array{int, int}|null
     */
    private function pair(mixed $value): ?array
    {
        if (is_array($value) && count($value) === 2 && is_int($value[0] ?? null) && is_int($value[1] ?? null)) {
            return [$value[0], $value[1]];
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function matches(string $json, string $repo, string $path): array
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! isset($data['matches']) || ! is_array($data['matches'])) {
            throw new RuntimeException("$repo/$path has no \"matches\" list.");
        }

        return $data['matches'];
    }
}
