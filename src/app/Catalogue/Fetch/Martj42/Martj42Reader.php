<?php

namespace App\Catalogue\Fetch\Martj42;

use App\Catalogue\Fetch\GithubFiles;
use RuntimeException;

/**
 * Reads the four martj42/international_results files (`results.csv`, `goalscorers.csv`, `shootouts.csv`,
 * `former_names.csv`). A pure parser: text in, raw rows with team and player names out, no HTTP and no identity
 * resolution. Each method takes the file's text and the repo, sha and path that make the `ref` (`#L<line>`).
 *
 * The line of a row is its physical line in the file, the header being line 1. A line that is empty is skipped without
 * a row and without moving the count: a test fixture keeps the real line numbers by blanking the rows it drops.
 *
 * The files write "NA" for an unknown value and `TRUE`/`FALSE` for the flags. Scores include extra time and exclude
 * shootouts (martj42 README). A goal's `minute` is the minute without added time ("45" for openfootball's "45+1")
 * and null for "NA"; a goal with scorer "NA" has `name` null.
 *
 * @phpstan-type Score list{int, int}
 * @phpstan-type MatchRow array{date: string, home_name: string, away_name: string, score: Score, tournament: string, city: string, country: string, neutral: bool, ref: string}
 * @phpstan-type GoalRow array{date: string, home_name: string, away_name: string, team_name: string, name: string|null, minute: int|null, penalty: bool, own_goal: bool, ref: string}
 * @phpstan-type ShootoutRow array{date: string, home_name: string, away_name: string, winner_name: string, first_shooter_name: string|null, ref: string}
 * @phpstan-type FormerNameRow array{current: string, former: string, from: string, to: string, ref: string}
 */
final class Martj42Reader
{
    /**
     * `results.csv`: `date,home_team,away_team,home_score,away_score,tournament,city,country,neutral`. A fixture that
     * is not played yet has "NA" for both scores and gives no row; one "NA" score with a number is an error.
     *
     * @return list<MatchRow>
     */
    public function results(string $csv, string $repo, string $sha, string $path): array
    {
        $rows = [];
        foreach ($this->rows($csv, ['date', 'home_team', 'away_team', 'home_score', 'away_score', 'tournament', 'city', 'country', 'neutral'], $repo, $sha, $path) as [$row, $ref]) {
            if ($this->unknown($row['home_score']) === null && $this->unknown($row['away_score']) === null) {
                continue;
            }

            $rows[] = [
                'date' => $this->date($row['date'], $ref),
                'home_name' => $row['home_team'],
                'away_name' => $row['away_team'],
                'score' => [$this->int($row['home_score'], $ref), $this->int($row['away_score'], $ref)],
                'tournament' => $row['tournament'],
                'city' => $row['city'],
                'country' => $row['country'],
                'neutral' => $this->bool($row['neutral'], $ref),
                'ref' => $ref,
            ];
        }

        return $rows;
    }

    /**
     * `goalscorers.csv`: `date,home_team,away_team,team,scorer,minute,own_goal,penalty,assist`. `team` is the team
     * the goal counts for: an own goal is on the benefiting team. `assist` is not read.
     *
     * @return list<GoalRow>
     */
    public function goals(string $csv, string $repo, string $sha, string $path): array
    {
        $rows = [];
        foreach ($this->rows($csv, ['date', 'home_team', 'away_team', 'team', 'scorer', 'minute', 'own_goal', 'penalty', 'assist'], $repo, $sha, $path) as [$row, $ref]) {
            $rows[] = [
                'date' => $this->date($row['date'], $ref),
                'home_name' => $row['home_team'],
                'away_name' => $row['away_team'],
                'team_name' => $row['team'],
                'name' => $this->unknown($row['scorer']),
                'minute' => ($minute = $this->unknown($row['minute'])) === null ? null : $this->int($minute, $ref),
                'penalty' => $this->bool($row['penalty'], $ref),
                'own_goal' => $this->bool($row['own_goal'], $ref),
                'ref' => $ref,
            ];
        }

        return $rows;
    }

    /**
     * `shootouts.csv`: `date,home_team,away_team,winner,first_shooter`. `first_shooter` is empty or "NA" in 466 of
     * the 734 rows at the pin: null.
     *
     * @return list<ShootoutRow>
     */
    public function shootouts(string $csv, string $repo, string $sha, string $path): array
    {
        $rows = [];
        foreach ($this->rows($csv, ['date', 'home_team', 'away_team', 'winner', 'first_shooter'], $repo, $sha, $path) as [$row, $ref]) {
            $rows[] = [
                'date' => $this->date($row['date'], $ref),
                'home_name' => $row['home_team'],
                'away_name' => $row['away_team'],
                'winner_name' => $row['winner'],
                'first_shooter_name' => $this->unknown($row['first_shooter']),
                'ref' => $ref,
            ];
        }

        return $rows;
    }

    /**
     * `former_names.csv`: `current,former,start_date,end_date`. `current` is the team's name today, `former` the
     * name it had from `start_date` to `end_date`.
     *
     * @return list<FormerNameRow>
     */
    public function formerNames(string $csv, string $repo, string $sha, string $path): array
    {
        $rows = [];
        foreach ($this->rows($csv, ['current', 'former', 'start_date', 'end_date'], $repo, $sha, $path) as [$row, $ref]) {
            $rows[] = [
                'current' => $row['current'],
                'former' => $row['former'],
                'from' => $this->date($row['start_date'], $ref),
                'to' => $this->date($row['end_date'], $ref),
                'ref' => $ref,
            ];
        }

        return $rows;
    }

    /**
     * The goals of the matches of one tournament (`results.csv` column `tournament`, e.g. "FIFA World Cup"), found
     * by date and the two teams. With `$from` and `$to` (inclusive, "YYYY-MM-DD") only the matches between them.
     *
     * @param  list<MatchRow>  $matches
     * @param  list<GoalRow>  $goals
     * @return list<GoalRow>
     */
    public function goalsOfTournament(array $matches, array $goals, string $tournament, ?string $from = null, ?string $to = null): array
    {
        $keys = [];
        foreach ($matches as $match) {
            if ($match['tournament'] === $tournament && ($from === null || $match['date'] >= $from) && ($to === null || $match['date'] <= $to)) {
                $keys[$match['date']."\0".$match['home_name']."\0".$match['away_name']] = true;
            }
        }

        return array_values(array_filter($goals, fn (array $goal) => isset($keys[$goal['date']."\0".$goal['home_name']."\0".$goal['away_name']])));
    }

    /**
     * @param  list<string>  $columns  the header the file must have
     * @return list<array{array<string, string>, string}> the row by column name and its ref
     */
    private function rows(string $csv, array $columns, string $repo, string $sha, string $path): array
    {
        $lines = preg_split('/\r\n|\n|\r/', preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv) ?: [];
        if (str_getcsv($lines[0] ?? '', ',', '"', '') !== $columns) {
            throw new RuntimeException("$repo/$path does not start with the header ".implode(',', $columns).'.');
        }

        $rows = [];
        foreach (array_slice($lines, 1, null, true) as $index => $line) {
            if (mb_trim($line) === '') {
                continue;
            }
            $ref = GithubFiles::lineRef($repo, $sha, $path, $index + 1);
            if (mb_substr_count($line, '"') % 2 !== 0) {
                throw new RuntimeException("$ref has a quoted field that runs over several lines.");
            }
            $fields = str_getcsv($line, ',', '"', '');
            if (count($fields) !== count($columns)) {
                throw new RuntimeException("$ref has ".count($fields).' fields, the header '.count($columns).'.');
            }
            $rows[] = [array_combine($columns, array_map(fn (?string $field) => (string) $field, $fields)), $ref];
        }

        return $rows;
    }

    private function unknown(string $value): ?string
    {
        return $value === '' || $value === 'NA' ? null : $value;
    }

    private function date(string $value, string $ref): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw new RuntimeException("$ref has the date \"$value\", not YYYY-MM-DD.");
        }

        return $value;
    }

    private function int(string $value, string $ref): int
    {
        if (preg_match('/^\d+$/D', $value) !== 1) {
            throw new RuntimeException("$ref has \"$value\" where a whole number belongs.");
        }

        return (int) $value;
    }

    private function bool(string $value, string $ref): bool
    {
        return match ($value) {
            'TRUE' => true,
            'FALSE' => false,
            default => throw new RuntimeException("$ref has \"$value\" where TRUE or FALSE belongs."),
        };
    }
}
