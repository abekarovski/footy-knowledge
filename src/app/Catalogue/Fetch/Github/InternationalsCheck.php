<?php

namespace App\Catalogue\Fetch\Github;

use App\Catalogue\Checks\CheckResult;
use App\Catalogue\Checks\ReferenceChecks;
use App\Catalogue\Reconciler;

/**
 * The World Cup 2022 check (owner decision 3) at fetch time: runs in the fetch that finds the committed files of the
 * other source in the catalogue directory, after the two sources' international matches, goals and shootouts were
 * reconciled with Reconciler::internationals(). The lines of a conflicting fact go on review.jsonl under the source of
 * martj42 (the fetch that runs last, so it always sees both sources), so a conflict never fails the check and the
 * files stay the same whichever fetch ran last: the openfootball fetch lists the conflicts for the check but leaves
 * the lines of review.jsonl as they are, and says when martj42's lines are out of date.
 */
final class InternationalsCheck
{
    /** The source whose review lines hold the conflicts between the two sources. */
    public const string OWNER = 'martj42';

    /**
     * @param  array{matches: list<array<string, mixed>>, goals: list<array<string, mixed>>, shootouts: list<array<string, mixed>>}  $own  the rows this fetch writes (shootouts: martj42's only)
     * @param  list<string>  $lines  the report lines this adds
     */
    public function run(string $source, array $own, CatalogueData $data, ReviewList $review, array &$lines): ?CheckResult
    {
        $other = $source === 'openfootball' ? 'martj42' : 'openfootball';
        $theirs = [
            'matches' => CatalogueData::read($data->dir, "{$other}/matches"),
            'goals' => CatalogueData::read($data->dir, "{$other}/goals"),
            'shootouts' => CatalogueData::read($data->dir, "{$other}/shootouts"),
        ];
        if ($theirs['matches'] === []) {
            $lines[] = "World Cup 2022 check skipped: no {$other}/matches.jsonl in {$data->dir}.";

            return null;
        }

        $open = $source === 'openfootball' ? $own : $theirs;
        $martj = $source === 'martj42' ? $own : $theirs;
        $reconciled = (new Reconciler)->internationals($open['matches'], $open['goals'], $martj['matches'], $martj['goals'], $martj['shootouts']);
        $conflicts = new ReviewList(self::OWNER);
        foreach ($reconciled['review'] as $row) {
            $conflicts->add($row['ref'], $row['kind'], $row['name'], $row['team'], $row['date'], $row['reason'], $row['candidates']);
        }
        $this->listUnpairedGoals($reconciled, $open, $martj, $conflicts);

        if ($source === self::OWNER) {
            foreach ($conflicts->rows() as $row) {
                $review->add($row['ref'], $row['kind'], $row['name'], $row['team'], $row['date'], $row['reason'], $row['candidates']);
            }
        } else {
            $committed = [];
            foreach ($data->review as $row) {
                if ($row['source'] === self::OWNER) {
                    $committed[$row['ref']."\0".$row['kind']."\0".$row['reason']] = true;
                }
            }
            $stale = count(array_filter($conflicts->rows(), fn (array $row): bool => ! isset($committed[$row['ref']."\0".$row['kind']."\0".$row['reason']])));
            if ($stale > 0) {
                $lines[] = "{$stale} conflicting international facts are not on review.jsonl yet: run --source=".self::OWNER.' to list them.';
            }
        }

        foreach (['matches', 'goals', 'shootouts'] as $type) {
            $counts = Reconciler::counts($reconciled[$type]);
            $lines[] = "International {$type} against {$other}: confirmed {$counts[Reconciler::CONFIRMED]}, single {$counts[Reconciler::SINGLE]}, conflicting {$counts[Reconciler::CONFLICTING]}";
        }

        return ReferenceChecks::worldCup2022($open['matches'], $open['goals'], $martj['matches'], $martj['goals'], $reconciled['goals'], [...$review->merged($data->review), ...$conflicts->rows()]);
    }

    /**
     * A goal that stays `single` in a match both sources have, and for which both sources have goals, is a goal the
     * two disagree on (another minute, another kind): it goes on review.jsonl as `conflicting`, so the World Cup 2022
     * check names it instead of failing on it. A goal with no scorer is already listed as unresolved.
     *
     * @param  array{matches: list<array<string, mixed>>, goals: list<array<string, mixed>>}  $reconciled
     * @param  array{matches: list<array<string, mixed>>, goals: list<array<string, mixed>>}  $open
     * @param  array{matches: list<array<string, mixed>>, goals: list<array<string, mixed>>}  $martj
     */
    private function listUnpairedGoals(array $reconciled, array $open, array $martj, ReviewList $review): void
    {
        $hasGoals = [];
        foreach ([...$open['goals'], ...$martj['goals']] as $goal) {
            $hasGoals[$goal['match']] = true;
        }
        $dates = [];
        foreach ([...$open['matches'], ...$martj['matches']] as $match) {
            $dates[$match['ref']] = $match['date'];
        }

        $both = [];
        foreach ($reconciled['matches'] as $fact) {
            if ($fact['confirmation'] === Reconciler::SINGLE) {
                continue;
            }
            if (isset($hasGoals[$fact['refs'][0]], $hasGoals[$fact['refs'][1]])) {
                $both[$fact['refs'][0]] = $both[$fact['refs'][1]] = true;
            }
        }

        foreach ($reconciled['goals'] as $fact) {
            $goal = $fact['row'];
            if ($fact['confirmation'] === Reconciler::SINGLE && $goal['scorer'] !== null && isset($both[$goal['match']])) {
                $review->add($goal['ref'], 'goal', (string) $goal['scorer_name'], $goal['team'], $dates[$goal['match']] ?? null, Reconciler::CONFLICTING, [$goal['scorer']]);
            }
        }
    }
}
