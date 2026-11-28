<?php

namespace App\Content\Drafting;

/**
 * Men's World Cup tournaments and matches from the three datasets at their pinned commits. Column names and values
 * ("<year> FIFA Men's World Cup", stage_name "final", tournament "FIFA World Cup", openfootball score {ft, et, p} or
 * [a, b]) were checked against the files at those commits.
 */
class WorldCupData
{
    public const string FJELSTUL_TOURNAMENT = "FIFA Men's World Cup";

    public const string MARTJ42_TOURNAMENT = 'FIFA World Cup';

    public function __construct(private readonly DatasetFetcher $fetcher) {}

    /** @param  array<string, string>  $row */
    public static function fjelstulMatch(array $row): MatchResult
    {
        return new MatchResult(
            date: $row['match_date'],
            team1: $row['home_team_name'],
            team2: $row['away_team_name'],
            score1: (int) $row['home_team_score'],
            score2: (int) $row['away_team_score'],
            stage: $row['stage_name'],
            extraTime: $row['extra_time'] === '1',
        );
    }

    public static function openfootballPath(int $year): string
    {
        return "{$year}/worldcup.json";
    }

    /**
     * Fjelstul tournaments.csv rows of the men's World Cup, keyed by year.
     *
     * @return array<int, array<string, string>>
     */
    public function fjelstulTournaments(): array
    {
        $rows = [];
        foreach ($this->fetcher->csv(Datasets::FJELSTUL, Datasets::FJELSTUL_TOURNAMENTS) as $row) {
            if ($row['tournament_name'] === "{$row['year']} ".self::FJELSTUL_TOURNAMENT) {
                $rows[(int) $row['year']] = $row;
            }
        }

        return $rows;
    }

    /**
     * Fjelstul matches.csv rows of one men's World Cup, in date order.
     *
     * @return list<array<string, string>>
     */
    public function fjelstulMatchRows(int $year): array
    {
        $rows = array_values(array_filter(
            $this->fetcher->csv(Datasets::FJELSTUL, Datasets::FJELSTUL_MATCHES),
            fn (array $row) => $row['tournament_name'] === "{$year} ".self::FJELSTUL_TOURNAMENT,
        ));
        usort($rows, fn (array $a, array $b) => [$a['match_date'], $a['match_id']] <=> [$b['match_date'], $b['match_id']]);

        return $rows;
    }

    /**
     * Every Fjelstul men's World Cup match, keyed by MatchResult::key().
     *
     * @return array<string, MatchResult>
     */
    public function fjelstulMatchesByKey(int $year): array
    {
        $matches = [];
        foreach ($this->fjelstulMatchRows($year) as $row) {
            $match = self::fjelstulMatch($row);
            $matches[$match->key()] = $match;
        }

        return $matches;
    }

    /**
     * Every martj42 results.csv match of the World Cup finals tournament with a score, keyed by MatchResult::key().
     *
     * @return array<string, MatchResult>
     */
    public function martj42MatchesByKey(): array
    {
        $matches = [];
        foreach ($this->fetcher->csv(Datasets::MARTJ42, Datasets::MARTJ42_RESULTS) as $row) {
            if ($row['tournament'] !== self::MARTJ42_TOURNAMENT || ! ctype_digit($row['home_score']) || ! ctype_digit($row['away_score'])) {
                continue;
            }
            $match = new MatchResult($row['date'], $row['home_team'], $row['away_team'], (int) $row['home_score'], (int) $row['away_score'], $row['tournament']);
            $matches[$match->key()] = $match;
        }

        return $matches;
    }

    /**
     * The matches with a score in openfootball <year>/worldcup.json, in date order (file order within a day).
     *
     * @return list<MatchResult>
     */
    public function openfootballMatches(int $year): array
    {
        $data = $this->fetcher->json(Datasets::OPENFOOTBALL_WORLDCUP, self::openfootballPath($year));
        $matches = [];
        foreach ((array) ($data['matches'] ?? []) as $match) {
            if (! is_array($match)) {
                continue;
            }
            $score = $match['score'] ?? null;
            $extraTime = is_array($score) && isset($score['et']);
            $final = match (true) {
                is_array($score) && array_is_list($score) => $score,
                is_array($score) => $score['et'] ?? $score['ft'] ?? null,
                default => null,
            };
            if (! is_array($final) || count($final) !== 2 || ! is_int($final[0]) || ! is_int($final[1])) {
                continue;
            }
            $matches[] = new MatchResult(
                date: (string) $match['date'],
                team1: (string) $match['team1'],
                team2: (string) $match['team2'],
                score1: $final[0],
                score2: $final[1],
                stage: (string) ($match['group'] ?? $match['round'] ?? ''),
                extraTime: $extraTime,
            );
        }
        usort($matches, fn (MatchResult $a, MatchResult $b) => $a->date <=> $b->date);

        return $matches;
    }
}
