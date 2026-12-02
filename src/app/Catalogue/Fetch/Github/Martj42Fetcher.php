<?php

namespace App\Catalogue\Fetch\Github;

use App\Catalogue\Fetch\GithubFiles;
use App\Catalogue\Fetch\Martj42\Martj42Reader;
use App\Catalogue\Identity\IdentityResolver;
use App\Content\Drafting\Datasets;
use Illuminate\Support\Carbon;

/**
 * `catalogue:fetch --source=martj42`: the four martj42/international_results files at the pinned commit, read with
 * Martj42Reader and resolved against the committed Wikidata snapshot (NameResolution), written as
 * martj42/{matches,goals,shootouts,team_names}.jsonl.
 *
 * - former_names.csv first: each row whose `current` name resolves to a men's national team becomes a team_names row
 *   on that team, and from then on the former name resolves to it on the days of its range. A row whose current name
 *   does not resolve goes on review.jsonl.
 * - A match is written when both names resolve at its date (owner decision 5: a team with no Wikidata national team
 *   item, such as the CONIFA sides, gives no match) and its key (date, home, away) is new. Otherwise one review line:
 *   `unresolved_team` (name "Home v Away"; every side that is ambiguous or unresolved also gets its own line, ref
 *   `<match ref>#home` or `#away`, naming the team as the file writes it) or `duplicate`. The goals and shootout of a match that is not written are not written either.
 * - A goal's scorer resolves against the squad of the World Cup or Euro of that year (the committed
 *   openfootball/squads.jsonl, the opponent's for an own goal), else against the people with a spell at the team that
 *   covers the year. An unresolved scorer stays a name and has a review line. A goal with no scorer name ("NA") is
 *   not written and has an `unreadable` line.
 * - A match with goals in its score and no row in goalscorers.csv is written without goals and counted.
 * - The World Cup 2022 check runs when the openfootball files are committed (InternationalsCheck).
 */
final class Martj42Fetcher extends GithubSourceFetcher
{
    public const string SOURCE = 'martj42';

    /** results.csv `tournament` => the openfootball competition whose squads give the scorers. */
    private const array SQUAD_TOURNAMENTS = ['FIFA World Cup' => 'world_cup', 'UEFA Euro' => 'euro'];

    public function fetch(string $path, string $runDir): FetchResult
    {
        $data = CatalogueData::load($path, (string) config('catalogue.runs_path'));
        $names = new NameResolution(self::SOURCE, $data);
        $names->assertOverrides();
        $review = new ReviewList(self::SOURCE);
        $today = Carbon::now()->format('Y-m-d');
        $reader = new Martj42Reader;
        $lines = ['Files:'];

        $read = [];
        foreach ($this->list ?? GithubFiles::martj42() as $file) {
            $sha = Datasets::SHAS[$file['repo']];
            $text = $this->download($file, $runDir);
            $rows = match ($file['kind']) {
                GithubFiles::MARTJ42_RESULTS => $reader->results($text, $file['repo'], $sha, $file['path']),
                GithubFiles::MARTJ42_GOALS => $reader->goals($text, $file['repo'], $sha, $file['path']),
                GithubFiles::MARTJ42_SHOOTOUTS => $reader->shootouts($text, $file['repo'], $sha, $file['path']),
                default => $reader->formerNames($text, $file['repo'], $sha, $file['path']),
            };
            $read[$file['kind']] = $rows;
            $lines[] = $this->fileLine($file, count($rows), 0);
        }

        $teamNameRows = $this->formerNames($read[GithubFiles::MARTJ42_FORMER_NAMES] ?? [], $names, $review, $today);
        $names->addTeamNames($teamNameRows);

        $stats = ['unresolved_team' => 0, 'duplicate' => 0];
        [$matchRows, $matchByKey] = $this->matches($read[GithubFiles::MARTJ42_RESULTS] ?? [], $names, $review, $today, $stats);
        [$goalRows, $goalStats] = $this->goals($read[GithubFiles::MARTJ42_GOALS] ?? [], $matchByKey, CatalogueData::read($path, 'openfootball/squads'), $names, $review, $today);
        [$shootoutRows, $shootoutsDropped] = $this->shootouts($read[GithubFiles::MARTJ42_SHOOTOUTS] ?? [], $matchByKey, $names, $review, $today);

        $withoutScorers = 0;
        foreach ($matchRows as $row) {
            if ($row['score'][0] + $row['score'][1] > 0 && ! isset($goalStats['read'][$row['ref']])) {
                $withoutScorers++;
            }
        }

        $lines[] = sprintf('%d matches written; %d matches not written: %d unresolved team, %d duplicate.', count($matchRows), $stats['unresolved_team'] + $stats['duplicate'], $stats['unresolved_team'], $stats['duplicate']);
        $lines[] = sprintf('%d matches without scorer data (a score above 0 and no row in goalscorers.csv): written without goals.', $withoutScorers);
        $lines[] = sprintf('Goals written: %d; left out: %d of matches not written, %d without a scorer name, %d with a team that is neither side.', count($goalRows), $goalStats['dropped'], $goalStats['unnamed'], $goalStats['team']);
        $lines[] = sprintf('Shootouts written: %d; left out: %d of matches not written or with a team that does not resolve.', count($shootoutRows), $shootoutsDropped);
        $lines[] = sprintf('Team names written: %d (former names).', count($teamNameRows));

        $checkLines = [];
        $checks = [];
        $international = (new InternationalsCheck)->run(self::SOURCE, ['matches' => $matchRows, 'goals' => $goalRows, 'shootouts' => $shootoutRows], $data, $review, $checkLines);
        if ($international !== null) {
            $checks[] = $international;
        }

        $files = $this->assemble([
            'martj42/matches' => $matchRows,
            'martj42/goals' => $goalRows,
            'martj42/shootouts' => $shootoutRows,
            'martj42/team_names' => $teamNameRows,
        ], $data, $names, $review);

        return new FetchResult($files, [...$lines, ...$this->resolutionLines($names, $review), ...$checkLines], $checks);
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the rows of former_names.csv
     * @return list<array<string, mixed>> the martj42/team_names.jsonl rows
     */
    private function formerNames(array $rows, NameResolution $names, ReviewList $review, string $today): array
    {
        $out = [];
        foreach ($rows as $row) {
            $team = $names->nationalTeam($row['ref'], $row['current'], null);
            if (! $team->isResolved()) {
                $review->addResolution($team);

                continue;
            }
            $out[] = ['team' => $team->qid, 'name' => $row['former'], 'from' => $row['from'], 'to' => $row['to'], 'ref' => $row['ref'], 'retrieved' => $today];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @param  array{unresolved_team: int, duplicate: int}  $stats
     * @return array{list<array<string, mixed>>, array<string, array{ref: string, home: string, away: string, date: string, tournament: string}>} the matches.jsonl rows and the written matches by date|home name|away name
     */
    private function matches(array $results, NameResolution $names, ReviewList $review, string $today, array &$stats): array
    {
        $rows = [];
        $byName = [];
        $seen = [];

        foreach ($results as $match) {
            $ref = $match['ref'];
            $label = $match['home_name'].' v '.$match['away_name'];
            $home = $names->nationalTeam($ref.'#home', $match['home_name'], $match['date']);
            $away = $names->nationalTeam($ref.'#away', $match['away_name'], $match['date']);
            if (! $home->isResolved() || ! $away->isResolved()) {
                $review->add($ref, 'match', $label, null, $match['date'], 'unresolved_team', IdentityResolver::sortQids([...$home->candidates, ...$away->candidates]));
                foreach ([$home, $away] as $side) {
                    $review->addResolution($side);
                }
                $stats['unresolved_team']++;

                continue;
            }

            $key = $match['date'].'|'.$home->qid.'|'.$away->qid;
            if (isset($seen[$key])) {
                $review->add($ref, 'match', $label, null, $match['date'], 'duplicate');
                $stats['duplicate']++;

                continue;
            }
            $seen[$key] = true;

            $rows[] = [
                'date' => $match['date'],
                'home' => $home->qid,
                'away' => $away->qid,
                'score' => $match['score'],
                'tournament' => $match['tournament'],
                'city' => $match['city'],
                'country' => $match['country'],
                'neutral' => $match['neutral'],
                'ref' => $ref,
                'retrieved' => $today,
            ];
            $byName[$match['date'].'|'.$match['home_name'].'|'.$match['away_name']] ??= [
                'ref' => $ref, 'home' => $home->qid, 'away' => $away->qid, 'date' => $match['date'], 'tournament' => $match['tournament'],
                'home_name' => $match['home_name'], 'away_name' => $match['away_name'],
            ];
        }

        return [$rows, $byName];
    }

    /**
     * @param  list<array<string, mixed>>  $goals  the rows of goalscorers.csv
     * @param  array<string, array<string, string>>  $matchByKey
     * @param  list<array<string, mixed>>  $squads  the committed openfootball/squads.jsonl
     * @return array{list<array<string, mixed>>, array{read: array<string, true>, dropped: int, unnamed: int, team: int}}
     */
    private function goals(array $goals, array $matchByKey, array $squads, NameResolution $names, ReviewList $review, string $today): array
    {
        $squadPeople = [];
        foreach ($squads as $line) {
            if ($line['person'] !== null) {
                $squadPeople[$line['competition'].'|'.$line['season'].'|'.$line['team']][] = $line['person'];
            }
        }

        $rows = [];
        $stats = ['read' => [], 'dropped' => 0, 'unnamed' => 0, 'team' => 0];

        foreach ($goals as $goal) {
            $match = $matchByKey[$goal['date'].'|'.$goal['home_name'].'|'.$goal['away_name']] ?? null;
            if ($match === null) {
                $stats['dropped']++;

                continue;
            }
            $stats['read'][$match['ref']] = true;

            $team = match ($goal['team_name']) {
                $match['home_name'] => $match['home'],
                $match['away_name'] => $match['away'],
                default => null,
            };
            if ($team === null) {
                $review->add($goal['ref'], 'goal', $goal['team_name'], null, $goal['date'], 'unresolved_team');
                $stats['team']++;

                continue;
            }
            if ($goal['name'] === null) {
                $review->add($goal['ref'], 'goal', 'NA', $team, $goal['date'], 'unreadable');
                $stats['unnamed']++;

                continue;
            }

            $year = (int) mb_substr($goal['date'], 0, 4);
            $scoringFor = $goal['own_goal'] ? ($team === $match['home'] ? $match['away'] : $match['home']) : $team;
            $pools = [];
            $competition = self::SQUAD_TOURNAMENTS[$match['tournament']] ?? null;
            $squad = $competition === null ? [] : ($squadPeople["{$competition}|{$year}|{$scoringFor}"] ?? []);
            if ($squad !== []) {
                $pools[] = IdentityResolver::sortQids($squad);
            }
            $pools[] = $names->candidatesAt($scoringFor, $year);

            $scorer = $names->person($goal['ref'], $goal['name'], $pools, $team, $goal['date']);
            $review->addResolution($scorer);
            $rows[] = [
                'match' => $match['ref'],
                'team' => $team,
                'scorer' => $scorer->qid,
                'scorer_name' => $goal['name'],
                'minute' => $goal['minute'],
                'penalty' => $goal['penalty'],
                'own_goal' => $goal['own_goal'],
                'ref' => $goal['ref'],
                'retrieved' => $today,
            ];
        }

        return [$rows, $stats];
    }

    /**
     * @param  list<array<string, mixed>>  $shootouts  the rows of shootouts.csv
     * @param  array<string, array<string, string>>  $matchByKey
     * @return array{list<array<string, mixed>>, int} the shootouts.jsonl rows and the number left out
     */
    private function shootouts(array $shootouts, array $matchByKey, NameResolution $names, ReviewList $review, string $today): array
    {
        $rows = [];
        $dropped = 0;

        foreach ($shootouts as $shootout) {
            $match = $matchByKey[$shootout['date'].'|'.$shootout['home_name'].'|'.$shootout['away_name']] ?? null;
            if ($match === null) {
                $dropped++;

                continue;
            }

            $winner = $this->side($shootout['winner_name'], $match, $shootout['ref'].'#winner', $names, $review);
            $first = $shootout['first_shooter_name'] === null ? null : $this->side($shootout['first_shooter_name'], $match, $shootout['ref'].'#first', $names, $review);
            if ($winner === null) {
                $dropped++;

                continue;
            }
            $rows[] = ['match' => $match['ref'], 'winner' => $winner, 'first_shooter' => $first, 'ref' => $shootout['ref'], 'retrieved' => $today];
        }

        return [$rows, $dropped];
    }

    /**
     * The QID of a team named in a shootout row: a side of the match by its name, else resolved like any country.
     *
     * @param  array<string, string>  $match
     */
    private function side(string $name, array $match, string $ref, NameResolution $names, ReviewList $review): ?string
    {
        if ($name === $match['home_name']) {
            return $match['home'];
        }
        if ($name === $match['away_name']) {
            return $match['away'];
        }
        $team = $names->nationalTeam($ref, $name, $match['date']);
        $review->addResolution($team);

        return $team->qid;
    }
}
