<?php

namespace App\Catalogue\Fetch\Openfootball;

use App\Catalogue\Fetch\GithubFiles;
use App\Catalogue\Season;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Reads a Football.TXT season file of openfootball/england (`<season>/1-premierleague.txt`), openfootball/euro
 * (`<year>--<host>/euro.txt`) or openfootball/champions-league (`<season>/cl.txt`). A pure parser: text in, raw match
 * rows with team names out. The files are hand-kept and their layout changes from edition to edition, so one parser
 * reads every form it finds there; a line it cannot read goes to `skipped()`, never into a row.
 *
 * Read, per line:
 *  - `▪ Group A` and `▪ Matchday 3`: the round of the matches below it;
 *  - a date (`Sat Aug 15`, `June 12`, `Wed Sep 7 2022`), alone or in front of a match; the year is the one in the date
 *    or, in a split season, the first year until a date falls more than 200 days before the latest date read so far
 *    (the new year: December to January), the last year from then on. A date a few weeks or months before the latest
 *    (a Champions League file lists its groups one after the other) stays in the year, and a season that runs into
 *    July or August (2019-20) reads right;
 *  - a match line: an optional time, an optional `@ venue`, then `Home  2-1 (1-0)  Away` or `Home v Away  2-1 (1-0)`.
 *    After the score come `a.e.t.`, `N-M pen.` and `(ft, ht)`, in any of these orders the files use:
 *    `4-5 pen. 1-1 a.e.t. (0-0)`, `2-1 a.e.t. (1-1, 1-0)`, `1-1 a.e.t., 5-4 pen.`, `0-0 (aet, 4-2 pen)`, `1-1 (9-8 pen)`.
 *
 * Scores: the score before `a.e.t.` is the score after extra time (`et`) and `score` is the score after 90 minutes.
 * Older files give only the score after extra time: `score` is then null, unless `et` is 0-0 (then the 90 minutes
 * ended 0-0 as well). A single `(0-0)` after `a.e.t.` is the half-time score. A match with no date line (the Euro
 * 1984 and 1992 group matches) has `date` null. Goals are not read (`goals` is empty): no England or Champions League
 * file has them, and the Euro goals come from martj42.
 *
 * @phpstan-type Score list{int, int}
 * @phpstan-type MatchRow array{competition: string, season: string, round: string|null, date: string|null, home_name: string, away_name: string, score: Score|null, ht: Score|null, et: Score|null, pens: Score|null, ref: string, goals: list<array<string, mixed>>, home_country: string|null, away_country: string|null}
 */
final class FootballTxtReader
{
    /** A date without a year this many days before the latest one read starts the next calendar year. */
    private const int DAYS_BACK = 200;

    private const array MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    /** A match line: what is before the score block (the first score on the line), the block, and what is after it. */
    private const string MATCH_LINE = <<<'REGEX'
        ~^(?<before>.*?)
        (?<![\d-])
        (?:(?<pen1>\d+-\d+)\s+pen\.?\s+)?
        (?<main>\d+-\d+)
        (?<aet>\s+a\.?e\.?t\.?)?
        (?:,\s*(?<pen2>\d+-\d+)\s+pen\.?)?
        (?:\s*\((?<p1>\d+-\d+)(?:\s*,\s*(?<p2>\d+-\d+))?\))?
        (?<after>.*)$~ux
        REGEX;

    /** A shootout in brackets after the teams: `(9-8 pen)`, `(aet, 4-2 pen)`. */
    private const string BRACKET_PENS = '~\(\s*(?<aet>a\.?e\.?t\.?,?\s*)?(?<pen>\d+-\d+)\s+pen\.?\s*\)~ui';

    /**
     * @return list<MatchRow>
     */
    public function parse(string $text, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($text, $competition, $season, $repo, $sha, $path)['matches'];
    }

    /**
     * The lines with a score `parse()` could not turn into a match.
     *
     * @return list<array{ref: string, reason: string}>
     */
    public function skipped(string $text, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        return $this->scan($text, $competition, $season, $repo, $sha, $path)['skipped'];
    }

    private static function dateRegex(): string
    {
        $month = 'Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?';

        // The day must not be the first digit of a score ("Marseille 1-0").
        return '/^(?:(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun|Mo|Tu|We|Th|Fr|Sa|Su)\.?\s+)?(?<month>'.$month.')\.?\s+(?<day>\d{1,2})(?![\d-])(?:\s+(?<year>\d{4}))?(?=\s|$)/u';
    }

    /**
     * @return array{matches: list<MatchRow>, skipped: list<array{ref: string, reason: string}>}
     */
    private function scan(string $text, string $competition, string $season, string $repo, string $sha, string $path): array
    {
        [$firstYear, $lastYear] = Season::years($season);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;

        $matches = [];
        $skipped = [];
        $round = null;
        $date = null;
        $inPenalties = false;
        $calendar = ['latest' => null, 'year' => $firstYear];

        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $index => $raw) {
            $line = mb_trim(preg_replace('/\s+#.*$/u', '', mb_trim($raw)) ?? '');
            if ($line === '') {
                $inPenalties = false;

                continue;
            }
            if ($line[0] === '=' || $line[0] === '#' || $line[0] === '(') {
                continue;
            }
            if (str_starts_with($line, '▪')) {
                $round = $this->round($line);
                $date = null;

                continue;
            }
            $label = preg_match('/^[\p{L}\p{M} .\'-]+:\s/u', $line) === 1;
            if (preg_match('/^Penalties?:/ui', $line) === 1) {
                $inPenalties = true;

                continue;
            }
            // The kicks of a shootout run over several lines ("2-1 Nehoda, 2-2 Flohe,") up to the line-ups or a blank line.
            if ($inPenalties && ! $label) {
                continue;
            }
            $inPenalties = false;
            if ($label || preg_match('/^Group\s+\S+\s*\|/u', $line) === 1) {
                continue;
            }

            $rest = $line;
            if (preg_match(self::dateRegex(), $rest, $dateMatch) === 1) {
                $rest = mb_ltrim(preg_replace(self::dateRegex(), '', $rest, 1) ?? $rest);
                $date = $this->date((int) $dateMatch['day'], $dateMatch['month'], isset($dateMatch['year']) && $dateMatch['year'] !== '' ? (int) $dateMatch['year'] : null, $firstYear, $lastYear, $calendar);
            }
            $rest = $this->withoutPrefix($rest);

            if (preg_match(self::MATCH_LINE, $rest, $score) !== 1) {
                continue;
            }

            $ref = GithubFiles::lineRef($repo, $sha, $path, $index + 1);
            $row = $this->match($score, $competition, $season, $round, $date, $ref);
            if ($row === null) {
                $skipped[] = ['ref' => $ref, 'reason' => 'a score without two team names: '.$line];

                continue;
            }
            $matches[] = $row;
        }

        return ['matches' => $matches, 'skipped' => $skipped];
    }

    /**
     * @param  array<int|string, string>  $score  the named groups of MATCH_LINE
     * @return MatchRow|null
     */
    private function match(array $score, string $competition, string $season, ?string $round, ?string $date, string $ref): ?array
    {
        $after = $score['after'];
        $before = mb_rtrim($score['before']);

        if (preg_match('/^(.+?)\s+v\s+(.+)$/u', $before, $teams) === 1) {
            $homeName = $teams[1];
            $awayName = $teams[2];
        } else {
            $homeName = $before;
            $awayName = preg_match('/^\s*(?<name>[^@(\s].*?)(?=\s{2,}|\s@|\s\(|$)/u', $after, $away) === 1 ? $away['name'] : '';
        }

        [$home, $homeCountry] = $this->team($homeName);
        [$away, $awayCountry] = $this->team($awayName);
        if ($home === '' || $away === '') {
            return null;
        }

        $main = $this->pair($score['main']);
        $p1 = ($score['p1'] ?? '') !== '' ? $this->pair($score['p1']) : null;
        $p2 = ($score['p2'] ?? '') !== '' ? $this->pair($score['p2']) : null;
        $pens = null;
        foreach (['pen1', 'pen2'] as $group) {
            if (($score[$group] ?? '') !== '') {
                $pens = $this->pair($score[$group]);
            }
        }
        $extraTime = ($score['aet'] ?? '') !== '';
        if (preg_match(self::BRACKET_PENS, $after, $bracket) === 1) {
            $pens = $this->pair($bracket['pen']);
            $extraTime = $extraTime || $bracket['aet'] !== '';
        }

        if ($extraTime) {
            $et = $main;
            // "(1-1, 0-1)" is (full time, half time), a single "(0-0)" the half time.
            $fullTime = $p2 !== null ? $p1 : null;
            $halfTime = $p2 ?? $p1;
            if ($fullTime === null && $et === [0, 0]) {
                $fullTime = [0, 0];
            }
        } else {
            $et = null;
            $fullTime = $main;
            $halfTime = $p1;
        }

        return [
            'competition' => $competition,
            'season' => $season,
            'round' => $round,
            'date' => $date,
            'home_name' => $home,
            'away_name' => $away,
            'score' => $fullTime,
            'ht' => $halfTime,
            'et' => $et,
            'pens' => $pens,
            'ref' => $ref,
            'goals' => [],
            'home_country' => $homeCountry,
            'away_country' => $awayCountry,
        ];
    }

    /** The round text of a `▪ ...` line without the date range after a `|`. */
    private function round(string $line): string
    {
        $text = mb_ltrim($line, '▪ ');
        $text = explode('|', $text, 2)[0];

        return mb_trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * @param  array{latest: string|null, year: int}  $calendar  the latest date read and the year in force; updated
     */
    private function date(int $day, string $month, ?int $year, int $firstYear, int $lastYear, array &$calendar): ?string
    {
        $number = self::MONTHS[mb_strtolower(mb_substr($month, 0, 3))];
        if ($year !== null) {
            $calendar['year'] = $year;
        } elseif ($firstYear !== $lastYear && $calendar['latest'] !== null && $calendar['year'] < $lastYear) {
            // More than 200 days before the latest date: the calendar year turned (a group listing goes back 2 months).
            // Feb 29 compares as Feb 28 of a year that has no Feb 29: the date itself is checked against the year it
            // ends up in below, so a leap day after the turn is found in the leap year.
            $earlier = CarbonImmutable::createFromFormat('!Y-n-j', "{$calendar['year']}-$number-".min($day, CarbonImmutable::create($calendar['year'], $number, 1)->daysInMonth));
            $latest = CarbonImmutable::createFromFormat('!Y-m-d', $calendar['latest']);
            if ($earlier !== null && $latest !== null && $latest->diffInDays($earlier, false) < -self::DAYS_BACK) {
                $calendar['year']++;
            }
        }
        $year ??= $calendar['year'];
        if (! checkdate($number, $day, $year)) {
            return null;
        }

        $date = sprintf('%04d-%02d-%02d', $year, $number, $day);
        $calendar['latest'] = $calendar['latest'] === null ? $date : max($calendar['latest'], $date);

        return $date;
    }

    /** Drops the times (`18:00`, `18:00 (19:00 EEST)`, `19:00 UTC+3`) and the `@ venue` in front of the teams. */
    private function withoutPrefix(string $rest): string
    {
        $rest = preg_replace('/^(?:\d{1,2}[:.]\d{2}(?:\s+UTC[+-]\d+)?(?:\s*\([^)]*\))?\s*)+/u', '', $rest) ?? $rest;
        if (str_starts_with($rest, '@')) {
            $rest = preg_replace('/^@\s*.*?(?:\s{2,}|$)/u', '', $rest) ?? $rest;
        }

        return $rest;
    }

    /**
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

    /**
     * @return array{int, int}
     */
    private function pair(string $score): array
    {
        $parts = explode('-', $score);
        if (count($parts) !== 2) {
            throw new RuntimeException("\"$score\" is not a score.");
        }

        return [(int) $parts[0], (int) $parts[1]];
    }
}
