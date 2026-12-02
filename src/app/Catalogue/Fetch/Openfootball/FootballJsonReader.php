<?php

namespace App\Catalogue\Fetch\Openfootball;

use App\Catalogue\Fetch\GithubFiles;
use App\Catalogue\Season;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Reads an openfootball/football.json season file (`<season>/en.1.json`, `uefa.cl.json`, ...). A pure parser: it takes
 * the text of the file and returns the raw match rows with team names, no HTTP and no identity resolution.
 *
 * A match is `{round, date, team1, team2, score}`; `score` is `{ft, ht, et, p}` (the full-time score after 90
 * minutes, half time, after extra time, the shootout), or, for a draw without half-time score, the bare list `[0, 0]`.
 * `ft` is the score after 90 minutes and `et` the score after extra time, as in the contract. Team names are kept as
 * the file spells them ("Arsenal FC", "Leicester City"); the Champions League's country suffix "(ESP)" moves to
 * `home_country` / `away_country`. Matches without a played score (fixtures, `status` cancelled or awarded) are not
 * rows: `skipped()` lists them.
 *
 * Source errors in a date: a match dated more than 200 days before the latest date the file has had so far is moved one
 * year on when the season has that year (the 2019-20 Premier League file dates Matchday 32 to 38, played from
 * 2020-07-01, as 2019-07-01 to 2019-07-26, after Matchday 31 on 2020-06-30); `corrected()` lists each with its old and
 * new date. Rearranged matches (Serie A 2019-20 goes back 112 days) and a Champions League listing group by group
 * (back 90 days from December to September) are no error and stay.
 *
 * @phpstan-type Score list{int, int}
 * @phpstan-type MatchRow array{competition: string, season: string, round: string, date: string, home_name: string, away_name: string, score: Score|null, ht: Score|null, et: Score|null, pens: Score|null, ref: string, goals: list<array<string, mixed>>, home_country: string|null, away_country: string|null}
 */
final class FootballJsonReader
{
    /** A date this many days before the latest one so far is taken for a source error. */
    private const int DAYS_BACK = 200;

    /**
     * @return list<MatchRow>
     */
    public function parse(string $json, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($json, $competition, $season, $repo, $sha, $path)['matches'];
    }

    /**
     * The matches `parse()` leaves out, each with its ref and the reason.
     *
     * @return list<array{ref: string, reason: string}>
     */
    public function skipped(string $json, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($json, $competition, $season, $repo, $sha, $path)['skipped'];
    }

    /**
     * The matches whose date `parse()` moved one year on because the file dates them before the season began.
     *
     * @return list<array{ref: string, from: string, to: string}>
     */
    public function corrected(string $json, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($json, $competition, $season, $repo, $sha, $path)['corrected'];
    }

    /**
     * @return array{matches: list<MatchRow>, skipped: list<array{ref: string, reason: string}>, corrected: list<array{ref: string, from: string, to: string}>}
     */
    private function scan(string $json, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! isset($data['matches']) || ! is_array($data['matches'])) {
            throw new RuntimeException("$repo/$path has no \"matches\" list.");
        }

        $lastYear = Season::years($season)[1];
        $matches = [];
        $skipped = [];
        $corrected = [];
        $latest = null;
        foreach ($data['matches'] as $index => $match) {
            $ref = GithubFiles::pointerRef($repo, $sha, $path, ['matches', $index]);
            if (! is_array($match) || ! is_string($match['team1'] ?? null) || ! is_string($match['team2'] ?? null)) {
                throw new RuntimeException("$ref is not a match with team1 and team2.");
            }

            if (isset($match['status'])) {
                $skipped[] = ['ref' => $ref, 'reason' => 'status '.(is_string($match['status']) ? $match['status'] : 'unknown')];

                continue;
            }

            $score = $match['score'] ?? null;
            $parts = is_array($score) && array_is_list($score) && $score !== [] ? ['ft' => $score] : $score;
            $fullTime = is_array($parts) ? $this->pair($parts['ft'] ?? null) : null;
            if ($fullTime === null) {
                $skipped[] = ['ref' => $ref, 'reason' => 'no score'];

                continue;
            }

            $date = $match['date'] ?? null;
            if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
                throw new RuntimeException("$ref has no date YYYY-MM-DD.");
            }

            $moved = $latest === null ? null : $this->oneYearOn($date, $latest, $lastYear);
            if ($moved !== null) {
                $corrected[] = ['ref' => $ref, 'from' => $date, 'to' => $moved];
                $date = $moved;
            }
            $latest = $latest === null ? $date : max($latest, $date);

            [$home, $homeCountry] = $this->team($match['team1']);
            [$away, $awayCountry] = $this->team($match['team2']);

            $matches[] = [
                'competition' => $competition,
                'season' => $season,
                'round' => is_string($match['round'] ?? null) ? $match['round'] : '',
                'date' => $date,
                'home_name' => $home,
                'away_name' => $away,
                'score' => $fullTime,
                'ht' => $this->pair($parts['ht'] ?? null),
                'et' => $this->pair($parts['et'] ?? null),
                'pens' => $this->pair($parts['p'] ?? null),
                'ref' => $ref,
                'goals' => [],
                'home_country' => $homeCountry,
                'away_country' => $awayCountry,
            ];
        }

        return ['matches' => $matches, 'skipped' => $skipped, 'corrected' => $corrected];
    }

    /**
     * $date one year on when it is more than DAYS_BACK days before $latest, the season has that year and the date is
     * then within DAYS_BACK days of $latest; else null.
     */
    private function oneYearOn(string $date, string $latest, int $lastYear): ?string
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $latest);
        if ($day === null || $last === null || $last->diffInDays($day, false) >= -self::DAYS_BACK) {
            return null;
        }
        $moved = $day->addYearNoOverflow();

        return $moved->year <= $lastYear && abs($last->diffInDays($moved, false)) <= self::DAYS_BACK ? $moved->format('Y-m-d') : null;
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
     * "Real Madrid (ESP)" gives ["Real Madrid", "ESP"]; a name without the three-letter suffix is kept whole.
     *
     * @return array{string, string|null}
     */
    private function team(string $name): array
    {
        $name = mb_trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if (preg_match('/^(.+?)\s*\(([A-Z]{3})\)$/u', $name, $match) === 1) {
            return [$match[1], $match[2]];
        }

        return [$name, null];
    }
}
