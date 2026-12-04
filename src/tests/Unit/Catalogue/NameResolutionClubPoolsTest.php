<?php

use App\Catalogue\Fetch\Github\CatalogueData;
use App\Catalogue\Fetch\Github\NameResolution;
use App\Catalogue\Identity\Resolution;

/*
 * The club lists NameResolution tries for a match, on small inline data: no database, no HTTP, no files.
 */

const POOL_SERIE_A = 'Q15804';

const POOL_BUNDESLIGA = 'Q82595';

/** Italy and Germany, each with a men's club, its women's section or department item, and a club in no edition. */
function clubPoolData(): CatalogueData
{
    $club = fn (string $qid, string $name, string $nation) => ['qid' => $qid, 'name' => $name, 'nation' => $nation, 'city' => null, 'founded_year' => null, 'stadiums' => [], 'sitelinks' => 40];
    $team = fn (string $qid) => ['team' => $qid, 'ref' => 'x'];
    $edition = fn (string $qid, string $competition, string $season, array $teams) => ['qid' => $qid, 'competition' => $competition, 'season' => $season, 'start' => null, 'end' => null, 'winner' => null, 'teams' => array_map($team, $teams), 'ref' => null, 'retrieved' => '2026-12-02', 'sitelinks' => 40];

    return new CatalogueData(
        dir: '/nowhere',
        people: [],
        names: [
            ['qid' => 'Q1543', 'names' => ['AC Milan', 'Milan']],
            ['qid' => 'Q55602896', 'names' => ['A.C. Milan', 'AC Milan']],
            ['qid' => 'Q15789', 'names' => ['FC Bayern Munich', 'FC Bayern München']],
            ['qid' => 'Q97905919', 'names' => ['FC Bayern München']],
            ['qid' => 'Q500', 'names' => ['Borussia Mönchengladbach']],
            ['qid' => 'Q7156', 'names' => ['FC Barcelona']],
        ],
        nationalTeams: [],
        nations: [
            ['qid' => 'Q38', 'name' => 'Italy', 'fifa_code' => 'ITA', 'confederation' => 'UEFA', 'sitelinks' => 40],
            ['qid' => 'Q183', 'name' => 'Germany', 'fifa_code' => 'GER', 'confederation' => 'UEFA', 'sitelinks' => 40],
            ['qid' => 'Q29', 'name' => 'Spain', 'fifa_code' => 'ESP', 'confederation' => 'UEFA', 'sitelinks' => 40],
            ['qid' => 'Q5705', 'name' => 'Catalonia', 'fifa_code' => null, 'confederation' => null, 'sitelinks' => 40],
        ],
        clubs: [
            $club('Q1543', 'AC Milan', 'Q38'),
            $club('Q55602896', 'A.C. Milan', 'Q38'),
            $club('Q4000', 'Spezia Calcio', 'Q38'),
            $club('Q15789', 'FC Bayern Munich', 'Q183'),
            $club('Q97905919', 'FC Bayern München', 'Q183'),
            $club('Q500', 'Borussia Mönchengladbach', 'Q183'),
            $club('Q7156', 'FC Barcelona', 'Q5705'),
        ],
        editions: [
            $edition('Q1', POOL_SERIE_A, '2020-21', ['Q1543']),
            $edition('Q2', POOL_SERIE_A, '2023-24', []),
            $edition('Q3', POOL_BUNDESLIGA, '2019-20', ['Q15789', 'Q500']),
            $edition('Q4', POOL_BUNDESLIGA, '2020-21', ['Q97905919', 'Q500']),
            $edition('Q5', 'Q18756', '2020-21', []),
            $edition('Q6', 'Q324867', '2019-20', ['Q7156']),
            $edition('Q7', 'Q324867', '2023-24', []),
        ],
        teamNames: [],
        overrides: [],
        review: [],
        candidates: [],
        candidatesPath: null,
    );
}

it('tries the edition\'s clubs first, loose, then the clubs of the same season\'s domestic leagues, then the clubs some men\'s edition lists, then the nation', function () {
    $pools = (new NameResolution('openfootball', clubPoolData()))->clubPools('serie_a', '2020-21', null);

    expect($pools)->toBe([
        ['clubs' => ['Q1543'], 'loose' => true],
        ['clubs' => ['Q4000', 'Q55602896'], 'loose' => true],
    ]);
});

it('settles a name the women\'s section shares with the men\'s club on the club a men\'s edition lists, where the edition has no team list', function () {
    $names = new NameResolution('openfootball', clubPoolData());

    $milan = $names->club('r', 'AC Milan', '2023-10-01', $names->clubPools('serie_a', '2023-24', null));

    expect($milan->status)->toBe(Resolution::RESOLVED)
        ->and($milan->qid)->toBe('Q1543');
    // The club in no edition is still found in the clubs of its nation.
    $spezia = $names->club('r', 'Spezia Calcio', '2023-10-01', $names->clubPools('serie_a', '2023-24', null));
    expect($spezia->qid)->toBe('Q4000');
});

it('resolves a Champions League club against the domestic league editions of its season and country, so it is the club that edition lists', function () {
    $names = new NameResolution('openfootball', clubPoolData());

    $in2019 = $names->club('r', 'FC Bayern München', '2019-11-01', $names->clubPools('champions_league', '2019-20', 'GER'));
    $in2020 = $names->club('r', 'FC Bayern München', '2020-11-01', $names->clubPools('champions_league', '2020-21', 'GER'));

    expect($in2019->qid)->toBe('Q15789')
        ->and($in2020->qid)->toBe('Q97905919');
});

it('resolves an abbreviation in every list but the list of every club there is', function () {
    $names = new NameResolution('openfootball', clubPoolData());

    $inEdition = $names->club('r', 'Bor. Mönchengladbach', '2019-11-01', $names->clubPools('bundesliga', '2019-20', null));
    $withoutList = $names->club('r', 'Bor. Mönchengladbach', '2023-11-01', $names->clubPools('bundesliga', '2023-24', null));
    $nationOnly = $names->club('r', 'Spez. Calcio', '2023-11-01', $names->clubPools('champions_league', '2023-24', null));

    expect($inEdition->qid)->toBe('Q500')
        ->and($inEdition->tier)->toBe(4)
        ->and($withoutList->qid)->toBe('Q500')
        ->and($nationOnly->status)->toBe(Resolution::UNRESOLVED);

    $inNation = $names->club('r', 'Spez. Calcio', '2023-11-01', $names->clubPools('champions_league', '2023-24', 'ITA'));
    expect($inNation->qid)->toBe('Q4000');
});

it('lists the clubs no earlier list held, the clubs of the nation, or every club without one, as the last list', function () {
    $names = new NameResolution('openfootball', clubPoolData());

    $nation = $names->clubPools('champions_league', '2023-24', 'ITA');
    $none = $names->clubPools('champions_league', '2023-24', null);

    expect($nation)->toBe([
        ['clubs' => ['Q1543'], 'loose' => true],
        ['clubs' => ['Q4000', 'Q55602896'], 'loose' => true],
    ])
        ->and($none)->toBe([
            ['clubs' => ['Q500', 'Q1543', 'Q7156', 'Q15789', 'Q97905919'], 'loose' => true],
            ['clubs' => ['Q4000', 'Q55602896'], 'loose' => false],
        ]);
});

it('finds a club of another nation than the league\'s in the league\'s own editions: FC Barcelona is Catalonia\'s and plays in La Liga', function () {
    $names = new NameResolution('openfootball', clubPoolData());

    $league = $names->club('r', 'FC Barcelona', '2023-10-01', $names->clubPools('la_liga', '2023-24', null));
    $champions = $names->club('r', 'FC Barcelona', '2023-10-01', $names->clubPools('champions_league', '2023-24', 'ESP'));

    expect($league->qid)->toBe('Q7156')
        ->and($champions->qid)->toBe('Q7156');
});

it('reads a club named in the source by a reviewed `team:<name>` override, and a ref override wins over it', function () {
    $data = clubPoolData();
    $data = new CatalogueData(
        $data->dir, $data->people, $data->names, $data->nationalTeams, $data->nations, $data->clubs, $data->editions, $data->teamNames,
        [
            ['source' => 'openfootball', 'ref' => 'team:Milano', 'qid' => 'Q1543', 'evidence' => 'https://www.wikidata.org/wiki/Q1543'],
            ['source' => 'openfootball', 'ref' => 'match#home', 'qid' => 'Q4000', 'evidence' => 'https://www.wikidata.org/wiki/Q4000'],
            ['source' => 'martj42', 'ref' => 'team:Milano', 'qid' => 'Q500', 'evidence' => 'https://example.org'],
        ],
        $data->review, $data->candidates, $data->candidatesPath,
    );
    $names = new NameResolution('openfootball', $data);
    $pools = $names->clubPools('serie_a', '2023-24', null);

    $byName = $names->club('match#away', 'Milano', '2023-10-01', $pools);
    $byRef = $names->club('match#home', 'Milano', '2023-10-01', $pools);

    expect($byName->status)->toBe(Resolution::RESOLVED)
        ->and($byName->qid)->toBe('Q1543')
        ->and($byName->tier)->toBe(0)
        ->and($byName->kind)->toBe('club')
        ->and($byRef->qid)->toBe('Q4000');
});
