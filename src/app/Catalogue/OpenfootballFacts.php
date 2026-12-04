<?php

namespace App\Catalogue;

use App\Catalogue\Checks\ReferenceChecks;
use App\Catalogue\Fetch\Competitions;

/**
 * What openfootball says about the editions, derived from its matches and squads: league tables, season winners and
 * the teams of every edition. Pure; catalogue:sync and content:generate-quickfire share it, so both read the same
 * facts.
 *
 * @phpstan-type LeagueTable array{teams: array<string, array<string, int|null>>, winner: ?string, ref: string, retrieved: string}
 * @phpstan-type Winner array{competition: string, season: string, team: string, ref: string, retrieved: string}
 */
final class OpenfootballFacts
{
    /**
     * The final table of every complete league season of the openfootball matches, by "competition QID|season": each
     * team's stats and position (null for a team that the tie-break does not separate from the team above or below
     * it), the winner (null when the first team is level on points with the second and the tie-break does not
     * separate them: no winner is written then) and the file the table came from. A season is complete when every team played
     * 2 * (teams - 1) matches. The league's own tie-break ranks teams level on points (ReferenceChecks::tieBreakOf():
     * head-to-head first in La Liga and Serie A, goal difference first elsewhere); a Serie A points tie for first or
     * 17th place from 2022-23 is decided by a play-off match that is not in the data, so those teams have no position
     * and the title no winner. Point deductions are not in the data.
     *
     * @return array<string, LeagueTable>
     */
    public static function leagueTables(FactIndex $index): array
    {
        $tables = [];
        foreach ($index->leagues() as $key => $league) {
            [$qid, $season] = explode('|', $key, 2);
            $competition = Competitions::keyOf($qid) ?? '';
            $playOffs = $competition === 'serie_a' && (int) mb_substr($season, 0, 4) >= 2022 ? [1, 17] : [];
            $table = ReferenceChecks::leagueStandings($league['rows'], ReferenceChecks::tieBreakOf($competition), $playOffs);
            $count = count($table);
            if ($count < 2) {
                continue;
            }
            foreach ($table as $row) {
                if ($row['played'] !== 2 * ($count - 1)) {
                    continue 2;
                }
            }

            $teams = [];
            foreach ($table as $position => $row) {
                $teams[$row['team']] = [
                    'position' => $row['tied'] ? null : $position + 1, 'played' => $row['played'], 'won' => $row['won'],
                    'drawn' => $row['drawn'], 'lost' => $row['lost'], 'goals_for' => $row['goals_for'],
                    'goals_against' => $row['goals_against'], 'points' => $row['points'],
                ];
            }
            $tables[$key] = [
                'teams' => $teams,
                'winner' => $table[0]['tied'] ? null : $table[0]['team'],
                'ref' => $league['ref'],
                'retrieved' => $league['retrieved'],
            ];
        }

        return $tables;
    }

    /**
     * Season winners by openfootball: the first team of a complete league table, and the winner of the one match of
     * round "Final" in any other competition (the score after extra time, else the shootout).
     *
     * @param  array<string, LeagueTable>  $tables  leagueTables()
     * @return list<Winner>
     */
    public static function winners(array $tables, FactIndex $index): array
    {
        $winners = [];
        foreach ($tables as $key => $table) {
            if ($table['winner'] !== null) {
                [$competition, $season] = explode('|', $key, 2);
                $winners[] = ['competition' => $competition, 'season' => $season, 'team' => $table['winner'], 'ref' => $table['ref'], 'retrieved' => $table['retrieved']];
            }
        }
        foreach ($index->finals() as $key => $matches) {
            $final = $matches[0];
            $score = $final['et'] ?? $final['score'];
            $winner = null;
            if (count($matches) === 1 && $score !== null) {
                if ($score[0] !== $score[1]) {
                    $winner = $score[0] > $score[1] ? $final['home'] : $final['away'];
                } elseif ($final['pens'] !== null && $final['pens'][0] !== $final['pens'][1]) {
                    $winner = $final['pens'][0] > $final['pens'][1] ? $final['home'] : $final['away'];
                }
            }
            if ($winner !== null) {
                [$competition, $season] = explode('|', $key, 2);
                $winners[] = ['competition' => $competition, 'season' => $season, 'team' => $winner, 'ref' => $final['ref'], 'retrieved' => $final['retrieved']];
            }
        }

        return $winners;
    }

    /**
     * The teams of every edition by openfootball, by "competition QID|season": team => ref and retrieval date of its
     * first match, else of its first squad line.
     *
     * @return array<string, array<string, array{string, string}>>
     */
    public static function editionTeams(FactIndex $index, CatalogueSnapshot $snapshot): array
    {
        $teams = $index->teams();
        foreach ($snapshot->stream('openfootball/squads') as $squad) {
            $key = Competitions::qidOf($squad['competition']).'|'.$squad['season'];
            $teams[$key][$squad['team']] ??= [$squad['ref'], $squad['retrieved']];
        }

        return $teams;
    }
}
