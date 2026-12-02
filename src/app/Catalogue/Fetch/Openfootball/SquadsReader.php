<?php

namespace App\Catalogue\Fetch\Openfootball;

use App\Catalogue\Fetch\GithubFiles;

/**
 * Reads an openfootball squads file: a World Cup's `more/<year>_squads.txt` (every team of the tournament, one
 * `== Team  # 26 Players` block each) or a Euro's `<year>--<host>/squads/<team>.txt` (one team, titled
 * `=  Germany - Euro 2024`). A pure parser: text in, raw squad lines with team names out.
 *
 * Lines:
 *  - `       9, Niclas FUELLKRUG,              FW,  b. 1993/02/09` (World Cup): shirt, name, position, born. The
 *    editions up to 1950 have no shirt numbers, `-` or no number is a null shirt, and a line may end after the
 *    position (born null);
 *  - `  9,  Niclas Füllkrug,    FW,   16/11  , b. 1993,  Borussia Dortmund (GER)` (Euro): shirt, name, position,
 *    caps/goals, birth year (born "1993", year precision), club.
 *
 * `born` is "YYYY-MM-DD" or "YYYY" (year precision, never widened to a day) or null. `position` is GK, DF, MF or FW
 * (null for the "?" of a few early lines). Managers (position MG) are not squad members: `skipped()` lists them, with
 * the lines that fit no layout.
 *
 * @phpstan-type SquadLine array{competition: string, season: string, team_name: string|null, name: string, shirt: int|null, position: string|null, born: string|null, ref: string}
 */
final class SquadsReader
{
    private const string WORLD_CUP_LINE = '/^\s*(?:(?<shirt>\d+|-)\s*,\s*)?(?<name>.+?)\s*,\s*(?<pos>GK|DF|MF|FW|MG|\?)\s*(?:,\s*(?:b\.\s*(?<year>\d{4})(?:\/(?<month>\d{2})\/(?<day>\d{2}))?)?)?\s*$/u';

    private const string EURO_LINE = '/^\s*(?<shirt>\d+|-)\s*,\s*(?<name>.+?)\s*,\s*(?<pos>GK|DF|MF|FW|MG|\?)\s*,\s*(?:[\d\/\s]*,\s*)?b\.\s*(?<year>\d{4})\s*(?:,.*)?$/u';

    /**
     * @return list<SquadLine>
     */
    public function parse(string $text, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($text, $competition, $season, $repo, $sha, $path)['lines'];
    }

    /**
     * Managers and unreadable lines, each with its ref and the reason ("manager" or the line).
     *
     * @return list<array{ref: string, reason: string}>
     */
    public function skipped(string $text, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($text, $competition, $season, $repo, $sha, $path)['skipped'];
    }

    /**
     * @return array{lines: list<SquadLine>, skipped: list<array{ref: string, reason: string}>}
     */
    private function scan(string $text, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;

        $lines = [];
        $skipped = [];
        $team = null;

        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $index => $raw) {
            $line = mb_rtrim($raw);
            $trimmed = mb_trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || preg_match('/^=+$/', $trimmed) === 1) {
                continue;
            }
            if (str_starts_with($trimmed, '==')) {
                $team = $this->teamFromHeader($trimmed);

                continue;
            }
            if (str_starts_with($trimmed, '=')) {
                $title = $this->teamFromTitle($trimmed);
                $team = $title ?? $team;

                continue;
            }

            $ref = GithubFiles::lineRef($repo, $sha, $path, $index + 1);
            if (preg_match(self::WORLD_CUP_LINE, $line, $match) !== 1 && preg_match(self::EURO_LINE, $line, $match) !== 1) {
                $skipped[] = ['ref' => $ref, 'reason' => 'unreadable line: '.$trimmed];

                continue;
            }
            if ($match['pos'] === 'MG') {
                $skipped[] = ['ref' => $ref, 'reason' => 'manager'];

                continue;
            }

            $lines[] = [
                'competition' => $competition,
                'season' => $season,
                'team_name' => $team,
                'name' => mb_trim(preg_replace('/\s+/u', ' ', $match['name']) ?? $match['name']),
                'shirt' => $match['shirt'] !== '' && $match['shirt'] !== '-' ? (int) $match['shirt'] : null,
                'position' => $match['pos'] === '?' ? null : $match['pos'],
                'born' => $this->born($match),
                'ref' => $ref,
            ];
        }

        return ['lines' => $lines, 'skipped' => $skipped];
    }

    /** "== Austria (AUT)   # 22 players" and "== Senegal     # 26 Players" give the team name. */
    private function teamFromHeader(string $line): ?string
    {
        $name = mb_trim(explode('#', mb_ltrim($line, '= '), 2)[0]);
        $name = mb_trim(preg_replace('/\s*\([A-Z]{3}\)$/u', '', $name) ?? $name);

        return $name === '' ? null : $name;
    }

    /** "=  Germany - Euro 2024" gives "Germany"; "= World Cup 2022     # 32 Teams" gives null. */
    private function teamFromTitle(string $line): ?string
    {
        return preg_match('/^=\s*(?<team>.+?)\s+-\s+Euro\s+\d{4}\s*$/u', $line, $match) === 1 ? $match['team'] : null;
    }

    /**
     * @param  array<int|string, string>  $match
     */
    private function born(array $match): ?string
    {
        $year = $match['year'] ?? '';
        if ($year === '') {
            return null;
        }
        if (($match['month'] ?? '') === '') {
            return $year;
        }

        return checkdate((int) $match['month'], (int) $match['day'], (int) $year) ? "$year-{$match['month']}-{$match['day']}" : null;
    }
}
