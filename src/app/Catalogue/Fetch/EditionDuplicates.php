<?php

namespace App\Catalogue\Fetch;

/**
 * Wikidata's P3450 (sports season of a league) is on items of other tiers and of split championships: the 2014-15
 * Segunda División carries La Liga, the 1921-22 Prima Categoria and Prima Divisione both carry Serie A. A
 * competition has one edition per season in the snapshot, so of the editions that share a competition and a season:
 * the one that lists participating teams is kept when it is the only one, else none is kept and each is reported.
 */
final class EditionDuplicates
{
    /**
     * @param  list<array<string, mixed>>  $editions  the rows of CatalogueFetcher::editions(): `key`, `qid`, `season`, `teams`, ...
     * @return array{kept: list<array<string, mixed>>, dropped: list<array{qid: string, reason: string}>}
     */
    public static function resolve(array $editions): array
    {
        $groups = [];

        foreach ($editions as $edition) {
            $groups[$edition['key'].'|'.$edition['season']][] = $edition;
        }

        $drop = [];
        $dropped = [];

        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }

            $withTeams = array_values(array_filter($group, fn (array $edition): bool => $edition['teams'] !== []));
            $keep = count($withTeams) === 1 ? $withTeams[0]['qid'] : null;

            foreach ($group as $edition) {
                if ($edition['qid'] === $keep) {
                    continue;
                }

                $drop[$edition['qid']] = true;
                $dropped[] = [
                    'qid' => $edition['qid'],
                    'reason' => "fails rule 4: {$edition['key']} has more than one edition item for the season {$edition['season']}, ".($keep === null
                        ? 'none or several list teams, so none is kept'
                        : "only {$keep} lists teams, which is kept"),
                ];
            }
        }

        return [
            'kept' => array_values(array_filter($editions, fn (array $edition): bool => ! isset($drop[$edition['qid']]))),
            'dropped' => $dropped,
        ];
    }
}
