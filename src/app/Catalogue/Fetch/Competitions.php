<?php

namespace App\Catalogue\Fetch;

use App\Enums\CompetitionType;
use InvalidArgumentException;

/**
 * The eight competitions the catalogue imports (competitions.jsonl), fixed, with what the Wikidata fetch needs to find
 * their editions. The keys are the `competition` values of the openfootball rows; the QIDs and the edition classes
 * were checked on Wikidata on 2026-12-01 (wbgetentities and SPARQL `?edition wdt:P3450 wd:<QID>`, every item of the
 * answers read):
 *
 * - QID: the English label of each item is the competition's name, except Serie A (Q15804), which has no `en` label,
 *   only `mul` "Serie A".
 * - `classes`: the edition item's P31 values that mark a real edition. A P31 filter alone is not enough (see the
 *   fetcher's edition rule); the classes are read from the items the competition's P3450 answer holds:
 *   - Q27020041 "sports season": the Premier League seasons 1992-93 to 2021-22 and 2025-26 and later, every
 *     Bundesliga, La Liga, Serie A and Ligue 1 season, and the World Cups 1930 to 2018 and 2026 (2022 carries it
 *     beside "tournament" Q500834 and "association football competition" Q1478437). The World Cup qualification
 *     groups are "qualification event" (Q2122052, not a class here), the 1942 and 1946 editions "cancelled sports
 *     event due to World War II" (Q107745617) and the ones after 2026 "future event" (Q64728935); none of them has a
 *     team or a winner either.
 *   - Q131459694 "association football season": the Premier League seasons 2022-23, 2023-24 and 2024-25 (Q111134726,
 *     Q116977381, Q124371422), which do not carry Q27020041 (the last one carries both).
 *   - Q123724352 "edition of the UEFA Champions League": the Champions League editions from 1955-56 (69 with teams).
 *     The 1999-2000 item (Q330050) carries only Q27020041 and is left out; so is the 2019-20 qualifying phase item
 *     (Q64547253, also Q27020041), which Q27020041 would let through.
 *   - Q107540719 "edition of the UEFA European Championship": every Euro, 1960 to 2036.
 * - `members`: league editions' clubs are the clubs whose P54 members the fetch pulls into people.jsonl; the
 *   national tournaments' teams only give candidates (candidates.jsonl).
 * - `nation`: the QID of the nation of a league (England, not the United Kingdom, which is the P17 of Q9448), null for
 *   the international and continental competitions.
 *
 * @phpstan-type Competition array{qid: string, type: CompetitionType, nation: string|null, classes: list<string>, members: bool}
 */
final class Competitions
{
    /** @var array<string, Competition> */
    public const array ALL = [
        'premier_league' => ['qid' => 'Q9448', 'type' => CompetitionType::League, 'nation' => 'Q21', 'classes' => ['Q27020041', 'Q131459694'], 'members' => true],
        'bundesliga' => ['qid' => 'Q82595', 'type' => CompetitionType::League, 'nation' => 'Q183', 'classes' => ['Q27020041'], 'members' => true],
        'la_liga' => ['qid' => 'Q324867', 'type' => CompetitionType::League, 'nation' => 'Q29', 'classes' => ['Q27020041'], 'members' => true],
        'serie_a' => ['qid' => 'Q15804', 'type' => CompetitionType::League, 'nation' => 'Q38', 'classes' => ['Q27020041'], 'members' => true],
        'ligue_1' => ['qid' => 'Q13394', 'type' => CompetitionType::League, 'nation' => 'Q142', 'classes' => ['Q27020041'], 'members' => true],
        'champions_league' => ['qid' => 'Q18756', 'type' => CompetitionType::Continental, 'nation' => null, 'classes' => ['Q123724352'], 'members' => false],
        'world_cup' => ['qid' => 'Q19317', 'type' => CompetitionType::International, 'nation' => null, 'classes' => ['Q27020041'], 'members' => false],
        'euro' => ['qid' => 'Q260858', 'type' => CompetitionType::International, 'nation' => null, 'classes' => ['Q107540719'], 'members' => false],
    ];

    /**
     * Editions whose P1923 (participating team) statements list only some of the teams: the 2022 FIFA World Cup
     * (Q284163) has 4 of 32 (the semi-finalists, with P1352 ranks); its 32 teams are on the 8 group items that its
     * P527 (has part) names, each of class "group during sports competition" (Q53945096) with 4 P1923 statements.
     * Their teams are added to the edition's, with the group statement as ref. Checked on 2026-12-01; no other World
     * Cup or Euro edition needs it (2018 and 2026 list 32 and 48 on the edition itself, their group parts also hold
     * qualification groups). UEFA Euro 2024 (Q15098367) lists none and its parts hold no group item: its winner is
     * all it gets.
     */
    public const string GROUP_CLASS = 'Q53945096';

    /** @var list<string> */
    public const array GROUP_EDITIONS = ['Q284163'];

    /** @return list<string> the keys, in file order */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return list<string> the QIDs, in the order of the keys */
    public static function qids(): array
    {
        return array_values(array_map(fn (array $competition) => $competition['qid'], self::ALL));
    }

    /** The key of a competition QID, null for one that is not imported. */
    public static function keyOf(string $qid): ?string
    {
        foreach (self::ALL as $key => $competition) {
            if ($competition['qid'] === $qid) {
                return $key;
            }
        }

        return null;
    }

    /** The QID of a key. */
    public static function qidOf(string $key): string
    {
        return self::ALL[$key]['qid'] ?? throw new InvalidArgumentException("Unknown competition \"{$key}\".");
    }
}
