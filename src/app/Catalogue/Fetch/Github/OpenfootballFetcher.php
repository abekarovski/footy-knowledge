<?php

namespace App\Catalogue\Fetch\Github;

use App\Catalogue\Checks\ReferenceChecks;
use App\Catalogue\Fetch\GithubFiles;
use App\Catalogue\Fetch\Openfootball\FootballJsonReader;
use App\Catalogue\Fetch\Openfootball\FootballTxtReader;
use App\Catalogue\Fetch\Openfootball\SquadsReader;
use App\Catalogue\Fetch\Openfootball\WorldCupReader;
use App\Catalogue\Identity\IdentityResolver;
use App\Catalogue\Identity\Resolution;
use App\Catalogue\Season;
use App\Content\Drafting\Datasets;
use Illuminate\Support\Carbon;

/**
 * `catalogue:fetch --source=openfootball`: the openfootball files of GithubFiles::openfootball() at their pinned
 * commits, read with the readers of App\Catalogue\Fetch\Openfootball and resolved against the committed Wikidata
 * snapshot (NameResolution), written as openfootball/{matches,goals,squads}.jsonl.
 *
 * - A match is written when its date is a day and both teams resolve (a World Cup or Euro: national teams at the match
 *   date; a league or Champions League: clubs, see NameResolution::clubPools()), and its key (date, home, away) is new
 *   in this source. Otherwise one review line: `undated`, `unresolved_team` (the name of the match is "Home v Away";
 *   every side that is ambiguous or unresolved also gets its own line, ref `<match ref>#home` or `#away`, naming the
 *   team as the file writes it, to put an override on) or `duplicate`.
 *   Its goals are not written.
 * - Squad lines resolve at the team and year of the edition, with the birth date when it is a day; the team of a block
 *   resolves at the edition's first dated match (else 1 July of the year). A line whose name does not resolve is
 *   written with `person` null and has a review line.
 * - A goal's scorer resolves against the squad of the edition for that team (the opponent's for an own goal), else
 *   against the people with a spell at the team that covers the year. An unresolved scorer stays a name.
 * - Line-ups of worldcup.json are not read: the squads give the pool.
 * - The 2015-16 Premier League check runs on the raw rows of that file when it is fetched; the World Cup 2022 check
 *   when the martj42 files are committed (InternationalsCheck).
 *
 * @phpstan-import-type MatchRow from FootballJsonReader
 */
final class OpenfootballFetcher extends GithubSourceFetcher
{
    public const string SOURCE = 'openfootball';

    public function fetch(string $path, string $runDir): FetchResult
    {
        $data = CatalogueData::load($path, (string) config('catalogue.runs_path'));
        $names = new NameResolution(self::SOURCE, $data);
        $names->assertOverrides();
        $review = new ReviewList(self::SOURCE);
        $today = Carbon::now()->format('Y-m-d');
        $lines = ['Files:'];

        $matches = [];
        $squadLines = [];
        $inProgress = [];
        $managers = 0;
        $premier = null;

        $json = new FootballJsonReader;
        $txt = new FootballTxtReader;
        $worldCup = new WorldCupReader;
        $squads = new SquadsReader;

        foreach ($this->list ?? GithubFiles::openfootball() as $file) {
            if ($file['in_progress']) {
                $inProgress[] = basename($file['repo']).'/'.$file['path'];

                continue;
            }
            $sha = Datasets::SHAS[$file['repo']];
            $text = $this->download($file, $runDir);
            $args = [$file['competition'], $file['season'], $file['repo'], $sha, $file['path']];
            $corrected = [];

            switch ($file['kind']) {
                case GithubFiles::FOOTBALL_JSON:
                    $rows = $json->parse($text, ...$args);
                    $skipped = $json->skipped($text, ...$args);
                    $corrected = $json->corrected($text, ...$args);
                    if ($file['competition'] === 'premier_league' && $file['season'] === '2015-16') {
                        $premier = $rows;
                    }
                    break;
                case GithubFiles::FOOTBALL_TXT:
                    $rows = $txt->parse($text, ...$args);
                    $skipped = $txt->skipped($text, ...$args);
                    break;
                case GithubFiles::WORLD_CUP_JSON:
                    $rows = $worldCup->parse($text, $file['season'], $file['repo'], $sha, $file['path']);
                    $skipped = $worldCup->skipped($text, $file['season'], $file['repo'], $sha, $file['path']);
                    break;
                default:
                    $rows = $squads->parse($text, ...$args);
                    $skipped = $squads->skipped($text, ...$args);
            }

            $isSquads = $file['kind'] === GithubFiles::SQUADS;
            foreach ($skipped as $entry) {
                if ($isSquads && $entry['reason'] === 'manager') {
                    $managers++;

                    continue;
                }
                $review->add($entry['ref'], $isSquads ? 'person' : 'match', $entry['reason'], null, null, 'unreadable');
            }
            $lines[] = $this->fileLine($file, count($rows), count($skipped));
            if ($corrected !== []) {
                $lines[] = $this->correctedLine($file, $corrected);
            }
            if ($isSquads) {
                array_push($squadLines, ...$rows);
            } else {
                array_push($matches, ...$rows);
            }
        }

        if ($inProgress !== []) {
            $lines[] = sprintf('%d in-progress file%s skipped (not downloaded): %s', count($inProgress), count($inProgress) === 1 ? '' : 's', implode(', ', $inProgress));
        }
        if ($managers > 0) {
            $lines[] = "{$managers} manager lines left out of the squads.";
        }

        $editionStart = [];
        foreach ($matches as $match) {
            if ($match['date'] !== null) {
                $key = $match['competition'].'|'.$match['season'];
                $editionStart[$key] = isset($editionStart[$key]) ? min($editionStart[$key], $match['date']) : $match['date'];
            }
        }

        [$squadRows, $squadPeople, $squadLinesDropped] = $this->squads($squadLines, $editionStart, $names, $review, $today);
        $stats = ['undated' => 0, 'unresolved_team' => 0, 'duplicate' => 0];
        [$matchRows, $goalRows] = $this->matches($matches, $squadPeople, $names, $review, $today, $stats);

        $lines[] = sprintf('Matches written: %d; not written: %d unresolved team, %d undated, %d duplicate.', count($matchRows), $stats['unresolved_team'], $stats['undated'], $stats['duplicate']);
        $lines[] = sprintf('Goals written: %d; squad lines written: %d (%d of them with no person), %d left out for an unresolved team.', count($goalRows), count($squadRows), count(array_filter($squadRows, fn (array $r): bool => $r['person'] === null)), $squadLinesDropped);

        $checks = [];
        if ($premier !== null) {
            $checks[] = ReferenceChecks::premierLeague201516($premier);
        }
        $checkLines = [];
        $international = (new InternationalsCheck)->run(self::SOURCE, ['matches' => $matchRows, 'goals' => $goalRows, 'shootouts' => []], $data, $review, $checkLines);
        if ($international !== null) {
            $checks[] = $international;
        }

        $files = $this->assemble([
            'openfootball/matches' => $matchRows,
            'openfootball/goals' => $goalRows,
            'openfootball/squads' => $squadRows,
        ], $data, $names, $review);

        return new FetchResult($files, [...$lines, ...$this->resolutionLines($names, $review), ...$checkLines], $checks);
    }

    /**
     * The report line of a file whose dates the reader moved one year on.
     *
     * @param  array{repo: string, path: string, competition: string, season: string, kind: string, in_progress: bool}  $file
     * @param  non-empty-list<array{ref: string, from: string, to: string}>  $corrected
     */
    private function correctedLine(array $file, array $corrected): string
    {
        $from = array_column($corrected, 'from');
        $to = array_column($corrected, 'to');
        $range = fn (array $dates): string => min($dates) === max($dates) ? min($dates) : min($dates).' to '.max($dates);

        return sprintf('  %s/%s: %d date%s moved one year on (source error): %s became %s', basename($file['repo']), $file['path'], count($corrected), count($corrected) === 1 ? '' : 's', $range($from), $range($to));
    }

    /**
     * @param  list<array<string, mixed>>  $squadLines
     * @param  array<string, string>  $editionStart  competition|season => the first dated match
     * @return array{list<array<string, mixed>>, array<string, list<string>>, int} the squads.jsonl rows, the resolved people by competition|season|team, the lines left out
     */
    private function squads(array $squadLines, array $editionStart, NameResolution $names, ReviewList $review, string $today): array
    {
        $rows = [];
        $people = [];
        $dropped = 0;
        $teams = [];

        foreach ($squadLines as $line) {
            $edition = $line['competition'].'|'.$line['season'];
            $year = Season::years($line['season'])[0];
            $date = $editionStart[$edition] ?? sprintf('%04d-07-01', $year);

            $teamKey = $edition.'|'.($line['team_name'] ?? '');
            if (! array_key_exists($teamKey, $teams)) {
                $resolution = $names->nationalTeam($line['ref'].'#team', (string) $line['team_name'], $date);
                $review->addResolution($resolution);
                $teams[$teamKey] = $resolution->qid;
            }
            $team = $teams[$teamKey];
            if ($team === null) {
                $dropped++;

                continue;
            }

            $person = $names->person($line['ref'], $line['name'], [$names->candidatesAt($team, $year, $line['born'])], $team, $date);
            $review->addResolution($person);
            if ($person->qid !== null) {
                $people[$edition.'|'.$team][] = $person->qid;
            }
            $rows[] = [
                'competition' => $line['competition'],
                'season' => $line['season'],
                'team' => $team,
                'person' => $person->qid,
                'name' => $line['name'],
                'shirt' => $line['shirt'],
                'born' => $line['born'],
                'ref' => $line['ref'],
                'retrieved' => $today,
            ];
        }

        return [$rows, array_map(IdentityResolver::sortQids(...), $people), $dropped];
    }

    /**
     * @param  list<array<string, mixed>>  $matches
     * @param  array<string, list<string>>  $squadPeople
     * @param  array{undated: int, unresolved_team: int, duplicate: int}  $stats
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>} the matches.jsonl and goals.jsonl rows
     */
    private function matches(array $matches, array $squadPeople, NameResolution $names, ReviewList $review, string $today, array &$stats): array
    {
        $matchRows = [];
        $goalRows = [];
        $seen = [];

        foreach ($matches as $match) {
            $ref = $match['ref'];
            $label = $match['home_name'].' v '.$match['away_name'];
            if ($match['date'] === null) {
                $review->add($ref, 'match', $label, null, null, 'undated');
                $stats['undated']++;

                continue;
            }

            $date = $match['date'];
            if (in_array($match['competition'], ['world_cup', 'euro'], true)) {
                $home = $names->nationalTeam($ref.'#home', $match['home_name'], $date);
                $away = $names->nationalTeam($ref.'#away', $match['away_name'], $date);
            } else {
                $home = $names->club($ref.'#home', $match['home_name'], $date, $names->clubPools($match['competition'], $match['season'], $match['home_country'] ?? null));
                $away = $names->club($ref.'#away', $match['away_name'], $date, $names->clubPools($match['competition'], $match['season'], $match['away_country'] ?? null));
            }
            if (! $home->isResolved() || ! $away->isResolved()) {
                $this->unresolvedMatch($review, $ref, $label, $date, $home, $away);
                $stats['unresolved_team']++;

                continue;
            }

            $key = $date.'|'.$home->qid.'|'.$away->qid;
            if (isset($seen[$key])) {
                $review->add($ref, 'match', $label, null, $date, 'duplicate');
                $stats['duplicate']++;

                continue;
            }
            $seen[$key] = true;

            $matchRows[] = [
                'competition' => $match['competition'],
                'season' => $match['season'],
                'round' => $match['round'],
                'date' => $date,
                'home' => $home->qid,
                'away' => $away->qid,
                'score' => $match['score'],
                'ht' => $match['ht'],
                'et' => $match['et'],
                'pens' => $match['pens'],
                'ref' => $ref,
                'retrieved' => $today,
            ];

            $year = (int) mb_substr($date, 0, 4);
            foreach ($match['goals'] as $goal) {
                $team = $goal['side'] === 'home' ? $home->qid : $away->qid;
                $scoringFor = $goal['own_goal'] ? ($goal['side'] === 'home' ? $away->qid : $home->qid) : $team;
                $squad = $squadPeople[$match['competition'].'|'.$match['season'].'|'.$scoringFor] ?? [];
                $pools = $squad === [] ? [] : [$squad];
                $pools[] = $names->candidatesAt($scoringFor, $year);

                $scorer = $names->person($goal['ref'], $goal['name'], $pools, $team, $date);
                $review->addResolution($scorer);
                $goalRows[] = [
                    'match' => $ref,
                    'team' => $team,
                    'scorer' => $scorer->qid,
                    'scorer_name' => $goal['name'],
                    'minute' => $goal['minute'],
                    'stoppage' => $goal['stoppage'],
                    'penalty' => $goal['penalty'],
                    'own_goal' => $goal['own_goal'],
                    'ref' => $goal['ref'],
                    'retrieved' => $today,
                ];
            }
        }

        return [$matchRows, $goalRows];
    }

    private function unresolvedMatch(ReviewList $review, string $ref, string $label, string $date, Resolution $home, Resolution $away): void
    {
        $candidates = IdentityResolver::sortQids([...$home->candidates, ...$away->candidates]);
        $review->add($ref, 'match', $label, null, $date, 'unresolved_team', $candidates);
        foreach ([$home, $away] as $side) {
            $review->addResolution($side);
        }
    }
}
