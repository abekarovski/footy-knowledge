<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync;
use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\PersonClues;
use App\Content\Generation\StepCandidate;
use App\Content\Generation\StepSources;
use App\Enums\Confirmation;
use App\Enums\Position;
use App\Models\Entity;
use App\Models\Honour;
use App\Models\Spell;
use App\Models\Squad;
use Tests\Fixtures\CatalogueFixture;

// The clues of a player, from a fixture snapshot written here and synced with the real catalogue sync: the nations
// Testland (Q770000001) and Otherland (Q770000002) with their men's teams, five clubs, five editions of the
// Champions League and the World Cup, and whatever people, spells, squads and goals a test adds.

// The pool rule of content.step_by_step.player is set here, as W1's config file has it: every test but the pool ones
// takes everybody in (any_era_sitelinks 0 lets every person pass).
beforeEach(function () {
    pclRule([]);
});

afterEach(function () {
    CatalogueFixture::cleanup();
});

const PCL_CL = 'openfootball/champions-league@abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef';
const PCL_WC = 'openfootball/worldcup@25260b1d629c74ade80b5724b0b7e21cd1104458';
const PCL_MARTJ = 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd';

const PCL_ALPHA = 'Q770000201';
const PCL_BETA = 'Q770000202';
const PCL_GAMMA = 'Q770000203';
const PCL_DELTA = 'Q770000204';
const PCL_ECHO = 'Q770000205';
const PCL_TESTLAND = 'Q770000301';
const PCL_OTHERLAND = 'Q770000302';

/** @return array<string, mixed> */
function pclClub(string $qid, string $name, int $sitelinks): array
{
    return ['qid' => $qid, 'name' => $name, 'nation' => null, 'city' => null, 'founded_year' => null, 'stadiums' => [], 'sitelinks' => $sitelinks];
}

/**
 * @param  array<string, mixed>  $overrides  the keys of content.step_by_step.player to change
 */
function pclRule(array $overrides): void
{
    config(['content.step_by_step.player' => [
        'career_from' => 1900, 'min_caps' => 0, 'club_competition_types' => ['league', 'continental'], 'any_era_sitelinks' => 0, ...$overrides,
    ]]);
}

/** @return array<string, mixed> */
function pclEdition(string $qid, string $competition, string $season, int $sitelinks, ?string $winner = null): array
{
    return ['qid' => $qid, 'competition' => $competition, 'season' => $season, 'start' => null, 'end' => null,
        'winner' => $winner === null ? null : ['team' => $winner, 'ref' => "$qid\$winner"],
        'teams' => $winner === null ? [] : [['team' => $winner, 'ref' => "$qid\$team"]],
        'ref' => "$qid\$edition", 'retrieved' => '2026-12-01', 'sitelinks' => $sitelinks];
}

/**
 * @param  list<array<string, mixed>>  $spells  of pclSpell()
 * @return array<string, mixed>
 */
function pclPerson(string $qid, string $name, array $spells, int $sitelinks = 60, ?string $born = '1987-06-24', ?string $position = 'forward'): array
{
    foreach ($spells as $i => $spell) {
        $spells[$i]['ref'] = "$qid\$spell-".($i + 1);
    }

    return ['qid' => $qid, 'name' => $name, 'born' => $born, 'nation' => null, 'position' => $position, 'spells' => $spells, 'sitelinks' => $sitelinks];
}

/** @return array<string, mixed> */
function pclSpell(string $team, ?string $start, ?string $end, ?int $apps = null, ?int $goals = null): array
{
    return ['team' => $team, 'start' => $start, 'end' => $end, 'loan' => false, 'league_apps' => $apps, 'league_goals' => $goals, 'ref' => '', 'retrieved' => '2026-12-01'];
}

/** @return array<string, mixed> */
function pclSquad(string $competition, string $season, string $team, string $person, ?int $shirt, int $line): array
{
    return ['competition' => $competition, 'season' => $season, 'team' => $team, 'person' => $person, 'name' => 'Squad Name', 'shirt' => $shirt,
        'born' => null, 'ref' => PCL_WC.":more/{$season}_squads.txt#L$line", 'retrieved' => '2026-12-01'];
}

/** @return array<string, mixed> */
function pclMatch(string $competition, string $season, string $date, string $home, string $away, int $line): array
{
    return ['competition' => $competition, 'season' => $season, 'round' => 'Group A', 'date' => $date, 'home' => $home, 'away' => $away,
        'score' => [2, 1], 'ht' => null, 'et' => null, 'pens' => null, 'ref' => PCL_CL.":$season/cup.txt#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * @param  array<string, mixed>  $match  of pclMatch()
 * @return array<string, mixed>
 */
function pclGoal(array $match, string $team, string $scorer, int $minute, int $line, bool $own = false): array
{
    return ['match' => $match['ref'], 'team' => $team, 'scorer' => $scorer, 'scorer_name' => 'Scorer Name', 'minute' => $minute, 'stoppage' => null,
        'penalty' => false, 'own_goal' => $own, 'ref' => PCL_CL.":{$match['season']}/cup.txt#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * The same match in martj42.
 *
 * @param  array<string, mixed>  $match  of pclMatch()
 * @return array<string, mixed>
 */
function pclMartjMatch(array $match, int $line): array
{
    return ['date' => $match['date'], 'home' => $match['home'], 'away' => $match['away'], 'score' => $match['score'], 'tournament' => 'FIFA World Cup',
        'city' => null, 'country' => null, 'neutral' => true, 'ref' => PCL_MARTJ.":results.csv#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * @param  array<string, mixed>  $match  of pclMartjMatch()
 * @return array<string, mixed>
 */
function pclMartjGoal(array $match, string $team, string $scorer, int $minute, int $line, bool $own = false): array
{
    return ['match' => $match['ref'], 'team' => $team, 'scorer' => $scorer, 'scorer_name' => 'Scorer Name', 'minute' => $minute,
        'penalty' => false, 'own_goal' => $own, 'ref' => PCL_MARTJ.":goalscorers.csv#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * Syncs a snapshot of the frame of this file and the given people and facts.
 *
 * @param  array<string, list<array<string, mixed>>>  $files  people, openfootball/squads, openfootball/matches,
 *                                                            openfootball/goals, martj42/matches, martj42/goals
 */
function pclSync(array $files): void
{
    $files += [
        'nations' => [
            ['qid' => 'Q770000001', 'name' => 'Testland', 'fifa_code' => null, 'confederation' => 'UEFA', 'sitelinks' => 150],
            ['qid' => 'Q770000002', 'name' => 'Otherland', 'fifa_code' => null, 'confederation' => 'UEFA', 'sitelinks' => 120],
        ],
        'stadiums' => [],
        'clubs' => [
            pclClub(PCL_ALPHA, 'Alpha Town', 20), pclClub(PCL_BETA, 'Beta United', 90), pclClub(PCL_GAMMA, 'Gamma City', 30),
            pclClub(PCL_DELTA, 'Delta Rovers', 40), pclClub(PCL_ECHO, 'Echo Wanderers', 30),
        ],
        'national_teams' => [
            ['qid' => PCL_TESTLAND, 'name' => "Testland men's national football team", 'nation' => 'Q770000001', 'gender' => 'men', 'sitelinks' => 70],
            ['qid' => PCL_OTHERLAND, 'name' => "Otherland men's national football team", 'nation' => 'Q770000002', 'gender' => 'men', 'sitelinks' => 60],
        ],
        'competitions' => [
            ['qid' => 'Q18756', 'name' => 'UEFA Champions League', 'type' => 'continental', 'nation' => null, 'sitelinks' => 90],
            ['qid' => 'Q19317', 'name' => 'FIFA World Cup', 'type' => 'international', 'nation' => null, 'sitelinks' => 200],
        ],
        'editions' => [
            pclEdition('Q770000401', 'Q18756', '2016-17', 25), pclEdition('Q770000402', 'Q18756', '2017-18', 70),
            pclEdition('Q770000403', 'Q18756', '2026-27', 5), pclEdition('Q770000404', 'Q19317', '2018', 40),
            pclEdition('Q770000405', 'Q19317', '2014', 25),
        ],
    ];
    $required = ['nations', 'stadiums', 'clubs', 'people'];
    $changes = array_fill_keys(['team_names', 'names', 'review', 'identity-overrides', 'martj42/shootouts', 'martj42/team_names'], null);

    foreach (['nations', 'stadiums', 'clubs', 'people', 'national_teams', 'competitions', 'editions', 'openfootball/matches', 'openfootball/goals',
        'openfootball/squads', 'martj42/matches', 'martj42/goals'] as $file) {
        $rows = $files[$file] ?? [];
        if (isset($rows[0]['qid'])) {
            usort($rows, fn (array $a, array $b): int => (int) mb_substr($a['qid'], 1) <=> (int) mb_substr($b['qid'], 1));
        }
        $changes[$file] = $rows === [] && ! in_array($file, $required, true) ? null : fn (): array => $rows;
    }

    app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make($changes)));
}

/** @return list<StepCandidate> */
function pclCandidates(?int $asOfYear = 2026, int $min = 50): array
{
    return (new PersonClues(new StepSources))->candidates(['player' => $min, 'club' => 50, 'nation' => 60, 'stadium' => 30, 'competition' => 80], $asOfYear);
}

function pclCandidate(string $qid, ?int $asOfYear = 2026): StepCandidate
{
    $found = array_values(array_filter(pclCandidates($asOfYear), fn (StepCandidate $candidate): bool => $candidate->qid === $qid));
    expect($found)->toHaveCount(1);

    return $found[0];
}

/** @return list<array{string, int, string}> type, rank and text of every clue, in the order the builder gives them */
function pclClues(StepCandidate $candidate): array
{
    return array_map(fn (Clue $clue): array => [$clue->type, $clue->rank, $clue->text], $candidate->clues);
}

/** @return list<string> the texts of the clues of one type, of one rank when given */
function pclTexts(StepCandidate $candidate, string $type, ?int $rank = null): array
{
    return array_values(array_map(
        fn (Clue $clue): string => $clue->text,
        array_filter($candidate->clues, fn (Clue $clue): bool => $clue->type === $type && ($rank === null || $clue->rank === $rank)),
    ));
}

function pclId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

/** Sets the confirmation of a person's spells that started in $year: catalogue:sync writes every spell as single. */
function pclConfirm(string $person, int $year, ?Confirmation $confirmation): void
{
    expect(Spell::query()->where('person_id', pclId($person))->where('started_year', $year)->update(['confirmation' => $confirmation?->value]))->toBe(1);
}

/**
 * A player (Q770000100) with a fact for every row of the ladder: spells at four clubs (one still open) and two
 * national teams, squads in three editions and goals in four.
 */
function pclStriker(): void
{
    $person = 'Q770000100';
    $first = pclMatch('champions_league', '2016-17', '2016-09-14', PCL_BETA, PCL_ALPHA, 100);
    $second = pclMatch('champions_league', '2017-18', '2017-09-13', PCL_BETA, PCL_GAMMA, 200);
    $future = pclMatch('champions_league', '2026-27', '2026-09-16', PCL_DELTA, PCL_ALPHA, 300);
    $cup = pclMatch('world_cup', '2018', '2018-06-15', PCL_TESTLAND, PCL_OTHERLAND, 400);
    $cupAgain = pclMartjMatch($cup, 9000);

    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [
            pclSpell(PCL_ALPHA, '2004', '2006', 50, 12),
            pclSpell(PCL_BETA, '2006-07-01', '2012-06-30', 200, 1001),
            pclSpell(PCL_GAMMA, '2012', '2012'),
            pclSpell(PCL_DELTA, '2014', null, 10, 3),
            pclSpell(PCL_TESTLAND, '2007', '2018', 104, 45),
            pclSpell(PCL_OTHERLAND, '2005', '2006', 5, 2),
        ])],
        'openfootball/squads' => [
            pclSquad('world_cup', '2018', PCL_TESTLAND, $person, 10, 1),
            pclSquad('champions_league', '2016-17', PCL_BETA, $person, 7, 2),
            pclSquad('champions_league', '2026-27', PCL_DELTA, $person, 99, 3),
        ],
        'openfootball/matches' => [$first, $second, $future, $cup],
        'openfootball/goals' => [
            pclGoal($first, PCL_BETA, $person, 10, 101),
            pclGoal($second, PCL_BETA, $person, 5, 201),
            pclGoal($second, PCL_BETA, $person, 20, 202),
            pclGoal($second, PCL_BETA, $person, 30, 203),
            pclGoal($future, PCL_DELTA, $person, 8, 301),
            pclGoal($cup, PCL_TESTLAND, $person, 12, 401),
            pclGoal($cup, PCL_TESTLAND, $person, 40, 402),
            pclGoal($cup, PCL_OTHERLAND, $person, 70, 403, true),
        ],
        'martj42/matches' => [$cupAgain],
        'martj42/goals' => [
            pclMartjGoal($cupAgain, PCL_TESTLAND, $person, 12, 9001),
            pclMartjGoal($cupAgain, PCL_TESTLAND, $person, 40, 9002),
            pclMartjGoal($cupAgain, PCL_OTHERLAND, $person, 70, 9003, true),
        ],
    ]);
}

it('makes every row of the player ladder with its exact text', function () {
    pclStriker();

    $candidate = pclCandidate('Q770000100');

    expect([$candidate->kind, $candidate->qid, $candidate->name, $candidate->sitelinks, $candidate->aliases, $candidate->nation, $candidate->tags])
        ->toBe(['player', 'Q770000100', 'Ada Striker', 60, ['Ada Striker'], 'Q770000001', []])
        ->and(pclClues($candidate))->toBe([
            ['born', 1, 'Born in 1987'],
            ['position', 2, 'Played as a forward'],
            ['shirt', 3, 'Wore number 7 at the 2016-17 UEFA Champions League'],
            ['shirt', 3, 'Wore number 10 at the 2018 FIFA World Cup'],
            ['tournament_goals', 4, 'Scored 1 goal at the 2016-17 UEFA Champions League'],
            ['tournament_goals', 4, 'Scored 2 goals at the 2018 FIFA World Cup'],
            ['league_goals', 5, 'Scored 12 league goals for Alpha Town'],
            ['club', 6, 'Played for Alpha Town from 2004 to 2006'],
            ['club', 6, 'Played for Gamma City in 2012'],
            ['nt_goals', 8, 'Scored 45 goals for Testland'],
            ['caps', 9, 'Won 104 caps for Testland'],
            ['club', 11, 'Played for Beta United from 2006 to 2012'],
        ]);
});

it('names the fact each clue states', function () {
    pclStriker();

    expect(array_map(fn (Clue $clue): array => [$clue->type, $clue->rank, $clue->fact], pclCandidate('Q770000100')->clues))->toBe([
        ['born', 1, 'born'],
        ['position', 2, 'position'],
        ['shirt', 3, 'edition:Q770000401'],
        ['shirt', 3, 'edition:Q770000404'],
        ['tournament_goals', 4, 'edition:Q770000401'],
        ['tournament_goals', 4, 'edition:Q770000404'],
        ['league_goals', 5, 'league_goals:'.PCL_ALPHA],
        ['club', 6, 'club:'.PCL_ALPHA],
        ['club', 6, 'club:'.PCL_GAMMA],
        ['nt_goals', 8, 'nt_goals:'.PCL_TESTLAND],
        ['caps', 9, 'caps:'.PCL_TESTLAND],
        ['club', 11, 'club:'.PCL_BETA],
    ]);
});

it('records the sitelinks of the entity a clue names and the entities it tags', function () {
    pclStriker();

    $clues = pclCandidate('Q770000100')->clues;

    expect(array_map(fn (Clue $clue): array => [$clue->type, $clue->sitelinks, $clue->tags], $clues))->toBe([
        ['born', 0, []],
        ['position', 0, []],
        ['shirt', 25, ['Q18756']],
        ['shirt', 40, ['Q19317']],
        ['tournament_goals', 25, ['Q18756']],
        ['tournament_goals', 40, ['Q19317']],
        ['league_goals', 20, [PCL_ALPHA]],
        ['club', 20, [PCL_ALPHA]],
        ['club', 30, [PCL_GAMMA]],
        ['nt_goals', 70, [PCL_TESTLAND, 'Q770000001']],
        ['caps', 70, [PCL_TESTLAND, 'Q770000001']],
        ['club', 90, [PCL_BETA]],
    ]);
});

it('cites the rows and columns each clue stands on', function () {
    pclStriker();

    $sources = [];
    foreach (pclCandidate('Q770000100')->clues as $clue) {
        $sources[$clue->text] = $clue->sources;
    }
    $spell = fn (int $n): array => [['url' => 'https://www.wikidata.org/wiki/Q770000100', 'note' => "Wikidata P54: Q770000100\$spell-$n, retrieved 2026-12-01"]];
    $column = fn (string $property): array => [['url' => 'https://www.wikidata.org/wiki/Q770000100', 'note' => "Wikidata $property: Q770000100"]];
    $cl = 'https://github.com/openfootball/champions-league/blob/abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef';
    $wc = 'https://github.com/openfootball/worldcup/blob/25260b1d629c74ade80b5724b0b7e21cd1104458';
    $martj = 'https://github.com/martj42/international_results/blob/ca84241bb3eed854a1956a2fab442fe4daad40dd';

    expect($sources['Played for Alpha Town from 2004 to 2006'])->toBe($spell(1))
        ->and($sources['Played for Gamma City in 2012'])->toBe($spell(3))
        ->and($sources['Played for Beta United from 2006 to 2012'])->toBe($spell(2))
        ->and($sources['Scored 12 league goals for Alpha Town'])->toBe($spell(1))
        ->and($sources['Scored 45 goals for Testland'])->toBe($spell(5))
        ->and($sources['Won 104 caps for Testland'])->toBe($spell(5))
        ->and($sources['Born in 1987'])->toBe($column('P569'))
        ->and($sources['Played as a forward'])->toBe($column('P413'))
        ->and($sources['Wore number 7 at the 2016-17 UEFA Champions League'])->toBe([
            ['url' => "$wc/more/2016-17_squads.txt#L2", 'note' => 'openfootball squad: '.PCL_WC.':more/2016-17_squads.txt#L2, retrieved 2026-12-01'],
        ])
        ->and($sources['Wore number 10 at the 2018 FIFA World Cup'])->toBe([
            ['url' => "$wc/more/2018_squads.txt#L1", 'note' => 'openfootball squad: '.PCL_WC.':more/2018_squads.txt#L1, retrieved 2026-12-01'],
        ])
        ->and($sources['Scored 1 goal at the 2016-17 UEFA Champions League'])->toBe([
            ['url' => "$cl/2016-17/cup.txt#L101", 'note' => 'openfootball goal: '.PCL_CL.':2016-17/cup.txt#L101, retrieved 2026-12-01'],
        ])
        // Counted over two rows, each given by both sources; the row with the smallest ref is cited, the own goal not
        // counted.
        ->and($sources['Scored 2 goals at the 2018 FIFA World Cup'])->toBe([
            ['url' => "$cl/2018/cup.txt#L401", 'note' => 'openfootball goal: '.PCL_CL.':2018/cup.txt#L401, retrieved 2026-12-01 (1 of 2 rows)'],
            ['url' => "$martj/goalscorers.csv#L9001", 'note' => 'martj42/international_results goal: '.PCL_MARTJ.':goalscorers.csv#L9001, retrieved 2026-12-01 (1 of 2 rows)'],
        ]);
});

it('takes edition clues only from editions that ended before the as-of year', function () {
    pclStriker();

    $in2018 = pclCandidate('Q770000100', 2018);
    $without = pclCandidate('Q770000100', null);

    expect(pclTexts($in2018, 'shirt'))->toBe(['Wore number 7 at the 2016-17 UEFA Champions League'])
        ->and(pclTexts($in2018, 'tournament_goals'))->toBe(['Scored 1 goal at the 2016-17 UEFA Champions League'])
        ->and(pclTexts(pclCandidate('Q770000100', 2017), 'shirt'))->toBe([])
        ->and(pclTexts($without, 'shirt'))->toBe([])
        ->and(pclTexts($without, 'tournament_goals'))->toBe([])
        ->and(pclTexts($without, 'caps'))->toBe(['Won 104 caps for Testland']);
});

it('picks the least sitelinked entities, on a tie the lower QID number and then the earlier year', function () {
    $person = 'Q770000100';
    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [
            pclSpell(PCL_ECHO, '1999', '2000', 20, 4),
            pclSpell(PCL_GAMMA, '2010', '2011'),
            pclSpell(PCL_GAMMA, '2002', '2003'),
            pclSpell(PCL_BETA, '2008', '2009', 30, 9),
            pclSpell(PCL_BETA, '2004', '2005'),
        ])],
        // Both editions have 25 sitelinks: the lower QID number is the Champions League's.
        'openfootball/squads' => [
            pclSquad('world_cup', '2014', PCL_TESTLAND, $person, 5, 1),
            pclSquad('champions_league', '2016-17', PCL_BETA, $person, 8, 2),
        ],
    ]);

    $candidate = pclCandidate($person);

    // Gamma and Echo have 30 sitelinks each, and Gamma the lower QID number; the next club is another one.
    expect(pclTexts($candidate, 'club', 6))->toBe(['Played for Gamma City from 2002 to 2003', 'Played for Echo Wanderers from 1999 to 2000'])
        ->and(pclTexts($candidate, 'club', 11))->toBe(['Played for Beta United from 2004 to 2005'])
        ->and(pclTexts($candidate, 'shirt'))->toBe(['Wore number 8 at the 2016-17 UEFA Champions League', 'Wore number 5 at the 2014 FIFA World Cup'])
        // Echo's is the only spell at that club; Beta has two.
        ->and(pclTexts($candidate, 'league_goals'))->toBe(['Scored 4 league goals for Echo Wanderers']);
});

it('gives only the best known club of a player with spells at one club', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_ALPHA, '2004', '2006')], born: null, position: null)]]);

    expect(pclClues(pclCandidate('Q770000100')))->toBe([['club', 11, 'Played for Alpha Town from 2004 to 2006']]);
});

// The same club can give the league goals (rank 5) and be the best known club (rank 11): two facts, two clues.
it('gives the league goals of a club and the club itself different facts', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_BETA, '2004', '2006', 50, 12)])]]);

    expect(array_map(fn (Clue $clue): array => [$clue->type, $clue->rank, $clue->fact], pclCandidate('Q770000100')->clues))->toBe([
        ['born', 1, 'born'],
        ['position', 2, 'position'],
        ['league_goals', 5, 'league_goals:'.PCL_BETA],
        ['club', 11, 'club:'.PCL_BETA],
    ]);
});

it('says whether a goal count can be true through a public static method', function (int $goals, ?int $apps, ?Position $position, bool $plausible) {
    expect(PersonClues::plausibleGoals($goals, $apps, $position))->toBe($plausible);
})->with([
    'a goal in every game' => [61, 61, Position::Forward, true],
    'more goals than games' => [571, 61, Position::Forward, false],
    'no number of games' => [318, null, Position::Midfielder, false],
    'a goalkeeper with 6' => [6, 100, Position::Goalkeeper, false],
    'a defender above half the games' => [51, 100, Position::Defender, false],
]);

it('offers the three least known clubs and the best known one, no more', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_ALPHA, '2000', '2001'),
        pclSpell(PCL_BETA, '2002', '2003'),
        pclSpell(PCL_GAMMA, '2004', '2005'),
        pclSpell(PCL_DELTA, '2006', '2007'),
        pclSpell(PCL_ECHO, '2008', '2009'),
    ])]]);

    $candidate = pclCandidate('Q770000100');

    // Delta (40) is neither among the three least known (Alpha 20, Gamma 30, Echo 30) nor the best known (Beta 90).
    expect(pclTexts($candidate, 'club', 6))->toBe([
        'Played for Alpha Town from 2000 to 2001', 'Played for Gamma City from 2004 to 2005', 'Played for Echo Wanderers from 2008 to 2009',
    ])->and(pclTexts($candidate, 'club', 11))->toBe(['Played for Beta United from 2002 to 2003']);
});

it('uses single, confirmed and unclassified facts and none a conflicting row contradicts', function () {
    $person = 'Q770000100';
    $old = pclMatch('world_cup', '2014', '2014-06-15', PCL_TESTLAND, PCL_OTHERLAND, 100);
    $new = pclMatch('world_cup', '2018', '2018-06-15', PCL_TESTLAND, PCL_OTHERLAND, 200);
    $oldAgain = pclMartjMatch($old, 9000);
    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [
            pclSpell(PCL_ALPHA, '2000', '2002'),
            pclSpell(PCL_ALPHA, '2001', '2002'),
            pclSpell(PCL_ALPHA, '2008', '2009'),
            pclSpell(PCL_GAMMA, '2003', '2004'),
            pclSpell(PCL_ECHO, '2005', '2006'),
            pclSpell(PCL_BETA, '2007', '2007'),
            pclSpell(PCL_OTHERLAND, '1998', '1999', 100, 50),
            pclSpell(PCL_TESTLAND, '2010', '2018', 3, 0),
        ])],
        'openfootball/squads' => [
            pclSquad('world_cup', '2014', PCL_TESTLAND, $person, 4, 1),
            pclSquad('world_cup', '2018', PCL_TESTLAND, $person, 6, 2),
        ],
        'openfootball/matches' => [$old, $new],
        'openfootball/goals' => [
            pclGoal($old, PCL_TESTLAND, $person, 12, 101),
            pclGoal($old, PCL_TESTLAND, $person, 30, 102),
            pclGoal($new, PCL_TESTLAND, $person, 50, 201),
        ],
        'martj42/matches' => [$oldAgain],
        // The second goal of 2014 agrees, the first has another minute: the reconciler writes it as conflicting.
        'martj42/goals' => [
            pclMartjGoal($oldAgain, PCL_TESTLAND, $person, 80, 9001),
            pclMartjGoal($oldAgain, PCL_TESTLAND, $person, 30, 9002),
        ],
    ]);
    pclConfirm($person, 2000, Confirmation::Conflicting);
    pclConfirm($person, 1998, Confirmation::Conflicting);
    pclConfirm($person, 2003, null);
    pclConfirm($person, 2007, Confirmation::Confirmed);
    Squad::query()->where('shirt_number', 4)->update(['confirmation' => Confirmation::Conflicting->value]);

    $candidate = pclCandidate($person);

    // The spell of 2001 overlaps the conflicting one of 2000 at the same club, the one of 2008 does not. The 2014
    // World Cup sorts first (25 sitelinks), but one of its goals and its squad row are conflicting.
    expect(pclClues($candidate))->toBe([
        ['born', 1, 'Born in 1987'],
        ['position', 2, 'Played as a forward'],
        ['shirt', 3, 'Wore number 6 at the 2018 FIFA World Cup'],
        ['tournament_goals', 4, 'Scored 1 goal at the 2018 FIFA World Cup'],
        ['club', 6, 'Played for Alpha Town from 2008 to 2009'],
        ['club', 6, 'Played for Gamma City from 2003 to 2004'],
        ['club', 6, 'Played for Echo Wanderers from 2005 to 2006'],
        ['caps', 9, 'Won 3 caps for Testland'],
        ['club', 11, 'Played for Beta United in 2007'],
    ])->and($candidate->nation)->toBe('Q770000001');
});

it('drops a fact that no source can be cited for', function () {
    pclSync([
        'people' => [pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_ALPHA, '2004', '2006'), pclSpell(PCL_GAMMA, '2007', '2008')])],
        'openfootball/squads' => [pclSquad('world_cup', '2018', PCL_TESTLAND, 'Q770000100', 10, 1)],
    ]);
    Spell::query()->where('started_year', 2004)->update(['source' => null, 'source_ref' => null, 'retrieved_at' => null]);
    Squad::query()->update(['source_ref' => 'nonsense']);

    $candidate = pclCandidate('Q770000100');

    expect(array_column(pclClues($candidate), 2))->toBe(['Born in 1987', 'Played as a forward', 'Played for Gamma City from 2007 to 2008']);
});

it('uses no spell that started before the player was born', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_BETA, '1984', '2019', 130, 12),
        pclSpell(PCL_ALPHA, '2005', '2006'),
        pclSpell(PCL_GAMMA, '1987', '1999'),
    ], born: '1987-06-24')]]);

    $candidate = pclCandidate('Q770000100');

    // Beta United, the most sitelinked club, would be the best known club and give the league goals.
    expect(pclTexts($candidate, 'club', 6))->toBe(['Played for Alpha Town from 2005 to 2006'])
        ->and(pclTexts($candidate, 'club', 11))->toBe(['Played for Gamma City from 1987 to 1999'])
        ->and(pclTexts($candidate, 'league_goals'))->toBe([]);
});

// A wrong year at the source, such as 53 years at Adana Demirspor, makes a spell nobody had.
it('uses no spell longer than 30 years', function (string $end, bool $used) {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_BETA, '1990', $end, 100, 12),
        pclSpell(PCL_TESTLAND, '1990', $end, 100, 12),
    ], born: '1970')]]);

    $candidate = pclCandidate('Q770000100');

    expect([
        pclTexts($candidate, 'club'), pclTexts($candidate, 'league_goals'), pclTexts($candidate, 'nt_goals'),
        pclTexts($candidate, 'caps'), $candidate->nation,
    ])->toBe($used
        ? [["Played for Beta United from 1990 to $end"], ['Scored 12 league goals for Beta United'], ['Scored 12 goals for Testland'], ['Won 100 caps for Testland'], 'Q770000001']
        : [[], [], [], [], null]);
})->with(['30 years' => ['2020', true], '31 years' => ['2021', false]]);

it('counts league goals only for the one spell at a club, once it ended', function () {
    pclSync(['people' => [
        pclPerson('Q770000100', 'Ada Striker', [
            pclSpell(PCL_ALPHA, '2000', '2001', null, 5),
            pclSpell(PCL_ALPHA, '2008', null),
            pclSpell(PCL_BETA, null, '2005', 1100, 1001),
            pclSpell(PCL_GAMMA, '2006', null, null, 7),
            pclSpell(PCL_DELTA, '2002', '2003', null, 0),
        ]),
        pclPerson('Q770000101', 'Bea Winger', [pclSpell(PCL_GAMMA, '2001', '2002', 30, 1)]),
    ]]);

    // A spell without a start year still gives its goals, but no "Played for" clue.
    expect(pclTexts(pclCandidate('Q770000100'), 'league_goals'))->toBe(['Scored 1,001 league goals for Beta United'])
        ->and(pclTexts(pclCandidate('Q770000100'), 'club', 11))->toBe(['Played for Delta Rovers from 2002 to 2003'])
        ->and(pclTexts(pclCandidate('Q770000101'), 'league_goals'))->toBe(['Scored 1 league goal for Gamma City']);
});

// Wikidata holds goal counts that cannot be true, such as 571 goals in 61 games.
it('states a goal count only when it can be true of the player', function (?string $position, ?int $apps, int $goals, bool $stated) {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_ALPHA, '2004', '2006', $apps, $goals),
        pclSpell(PCL_TESTLAND, '2007', '2010', $apps, $goals),
    ], position: $position)]]);

    $candidate = pclCandidate('Q770000100');

    expect(pclTexts($candidate, 'league_goals'))->toBe($stated ? ["Scored $goals league goals for Alpha Town"] : [])
        ->and(pclTexts($candidate, 'nt_goals'))->toBe($stated ? ["Scored $goals goals for Testland"] : []);
})->with([
    'a goal in every game' => ['forward', 61, 61, true],
    'more goals than games' => ['forward', 61, 571, false],
    'goals without a number of games' => ['midfielder', null, 318, false],
    'a goalkeeper with 5' => ['goalkeeper', 100, 5, true],
    'a goalkeeper with 6' => ['goalkeeper', 100, 6, false],
    'a defender with half the games' => ['defender', 100, 50, true],
    'a defender above half the games' => ['defender', 100, 51, false],
    'a midfielder with half the games' => ['midfielder', 100, 50, true],
    'a midfielder above half the games' => ['midfielder', 101, 51, false],
    'no position, a goal in every game' => [null, 100, 100, true],
]);

it('takes the league goals of the next club when a count cannot be true', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_ALPHA, '2000', '2001', 10, 30),
        pclSpell(PCL_GAMMA, '2002', '2003', 40, 12),
    ])]]);

    expect(pclTexts(pclCandidate('Q770000100'), 'league_goals'))->toBe(['Scored 12 league goals for Gamma City']);
});

it('gives a goalkeeper no tournament goals above 5', function (int $goals, array $texts) {
    $match = pclMatch('world_cup', '2018', '2018-06-15', PCL_TESTLAND, PCL_OTHERLAND, 100);
    pclSync([
        'people' => [pclPerson('Q770000100', 'Ada Keeper', [], position: 'goalkeeper')],
        'openfootball/matches' => [$match],
        'openfootball/goals' => array_map(fn (int $n): array => pclGoal($match, PCL_TESTLAND, 'Q770000100', $n, 100 + $n), range(1, $goals)),
    ]);

    expect(pclTexts(pclCandidate('Q770000100'), 'tournament_goals'))->toBe($texts);
})->with([
    '5 goals' => [5, ['Scored 5 goals at the 2018 FIFA World Cup']],
    '6 goals' => [6, []],
]);

it('takes the nation and the caps from the national team spell with the most caps', function () {
    pclSync(['people' => [
        pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_OTHERLAND, '2001', '2002', 1, 1), pclSpell(PCL_TESTLAND, '2000', '2001')]),
        // Still in the team: the nation counts, the caps do not.
        pclPerson('Q770000101', 'Bea Winger', [pclSpell(PCL_TESTLAND, '2015', null, 30, 4), pclSpell(PCL_OTHERLAND, '2001', '2002', 2, 1)]),
        // Two spells at the same team: neither holds all the caps.
        pclPerson('Q770000102', 'Cat Keeper', [pclSpell(PCL_TESTLAND, '1990', '1992', 20, 2), pclSpell(PCL_TESTLAND, '1996', '1998', 10, 1)]),
        // As many caps for both: the lower QID number.
        pclPerson('Q770000103', 'Dee Back', [pclSpell(PCL_OTHERLAND, '1990', '1992', 8, 0), pclSpell(PCL_TESTLAND, '1996', '1998', 8, 0)]),
        pclPerson('Q770000104', 'Eve Loner', [pclSpell(PCL_ALPHA, '1990', '1992')]),
    ]]);

    $striker = pclCandidate('Q770000100');
    $winger = pclCandidate('Q770000101');
    $keeper = pclCandidate('Q770000102');
    $back = pclCandidate('Q770000103');

    expect([$striker->nation, pclTexts($striker, 'nt_goals'), pclTexts($striker, 'caps')])
        ->toBe(['Q770000002', ['Scored 1 goal for Otherland'], ['Won 1 cap for Otherland']])
        ->and([$winger->nation, pclTexts($winger, 'nt_goals'), pclTexts($winger, 'caps')])->toBe(['Q770000001', [], []])
        ->and([$keeper->nation, pclTexts($keeper, 'nt_goals'), pclTexts($keeper, 'caps')])->toBe(['Q770000001', [], []])
        ->and([$back->nation, pclTexts($back, 'nt_goals'), pclTexts($back, 'caps')])->toBe(['Q770000001', [], ['Won 8 caps for Testland']])
        ->and(pclCandidate('Q770000104')->nation)->toBeNull();
});

it('names every position', function (string $position) {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [], position: $position)]]);

    expect(pclTexts(pclCandidate('Q770000100'), 'position'))->toBe(["Played as a $position"]);
})->with(['goalkeeper', 'defender', 'midfielder', 'forward']);

it('returns the people at or above the player threshold, by QID number', function () {
    pclSync(['people' => [
        pclPerson('Q770000100', 'Ada Striker', [], sitelinks: 50),
        pclPerson('Q770000101', 'Bea Winger', [], sitelinks: 49),
        pclPerson('Q7700099', 'Cat Keeper', [], sitelinks: 200, born: null, position: null),
    ]]);

    $candidates = pclCandidates();

    expect(array_map(fn (StepCandidate $candidate): string => $candidate->qid, $candidates))->toBe(['Q7700099', 'Q770000100'])
        ->and($candidates[0]->clues)->toBe([])
        ->and(pclCandidates(min: 201))->toBe([]);
});

// The title clue: a squad row of the national team that is the one winner of an edition that ended.
function pclTitleEditions(): array
{
    return [
        pclEdition('Q770000401', 'Q18756', '2016-17', 25), pclEdition('Q770000402', 'Q18756', '2017-18', 70),
        pclEdition('Q770000403', 'Q18756', '2026-27', 5), pclEdition('Q770000404', 'Q19317', '2018', 40, PCL_TESTLAND),
        pclEdition('Q770000405', 'Q19317', '2014', 25, PCL_TESTLAND),
    ];
}

it('makes a title clue from the best known edition the national team won with the player in its squad', function () {
    $in2014 = pclSquad('world_cup', '2014', PCL_TESTLAND, 'Q770000100', 5, 1);
    $in2018 = pclSquad('world_cup', '2018', PCL_TESTLAND, 'Q770000100', 10, 2);
    pclSync([
        'editions' => pclTitleEditions(),
        'people' => [pclPerson('Q770000100', 'Ada Striker', []), pclPerson('Q770000101', 'Bea Winger', [])],
        'openfootball/squads' => [$in2014, $in2018, pclSquad('world_cup', '2018', PCL_OTHERLAND, 'Q770000101', 4, 3)],
    ]);

    $title = array_values(array_filter(pclCandidate('Q770000100')->clues, fn (Clue $clue): bool => $clue->type === 'title'));
    $wc = 'https://github.com/openfootball/worldcup/blob/25260b1d629c74ade80b5724b0b7e21cd1104458';

    expect($title)->toHaveCount(1)
        ->and([$title[0]->rank, $title[0]->text, $title[0]->fact, $title[0]->sitelinks, $title[0]->tags])
        ->toBe([10, 'Won the 2018 FIFA World Cup with Testland', 'title:Q770000404', 40, ['Q19317']])
        ->and($title[0]->sources)->toBe([
            ['url' => "$wc/more/2018_squads.txt#L2", 'note' => 'openfootball squad: '.PCL_WC.':more/2018_squads.txt#L2, retrieved 2026-12-01'],
            ['url' => 'https://www.wikidata.org/wiki/Q770000404', 'note' => 'Wikidata P1346: Q770000404$winner, retrieved 2026-12-01'],
        ])
        // A squad of the other team, which did not win.
        ->and(pclTexts(pclCandidate('Q770000101'), 'title'))->toBe([]);
});

it('makes no title clue for an edition that has not ended or whose squad row is conflicting', function () {
    pclSync([
        'editions' => pclTitleEditions(),
        'people' => [pclPerson('Q770000100', 'Ada Striker', [])],
        'openfootball/squads' => [pclSquad('world_cup', '2018', PCL_TESTLAND, 'Q770000100', 10, 1)],
    ]);

    expect(pclTexts(pclCandidate('Q770000100'), 'title'))->toBe(['Won the 2018 FIFA World Cup with Testland'])
        ->and(pclTexts(pclCandidate('Q770000100', 2018), 'title'))->toBe([])
        ->and(pclTexts(pclCandidate('Q770000100', null), 'title'))->toBe([]);

    Squad::query()->update(['confirmation' => Confirmation::Conflicting->value]);

    expect(pclTexts(pclCandidate('Q770000100'), 'title'))->toBe([]);
});

it('makes no title clue for an edition whose winner the sources disagree on', function () {
    // Wikidata says Testland won the 2018 final, openfootball that Otherland did.
    $final = [...pclMatch('world_cup', '2018', '2018-07-15', PCL_TESTLAND, PCL_OTHERLAND, 500), 'round' => 'Final', 'score' => [0, 1]];
    pclSync([
        'editions' => pclTitleEditions(),
        'people' => [pclPerson('Q770000100', 'Ada Striker', [])],
        'openfootball/squads' => [pclSquad('world_cup', '2018', PCL_TESTLAND, 'Q770000100', 10, 1)],
        'openfootball/matches' => [$final],
    ]);

    expect(Honour::query()->where('confirmation', Confirmation::Conflicting)->count())->toBeGreaterThan(0)
        ->and(pclTexts(pclCandidate('Q770000100'), 'title'))->toBe([]);
});

it('makes no title clue for an edition with two winners', function () {
    pclSync([
        'editions' => pclTitleEditions(),
        'people' => [pclPerson('Q770000100', 'Ada Striker', [])],
        'openfootball/squads' => [pclSquad('world_cup', '2018', PCL_TESTLAND, 'Q770000100', 10, 1)],
    ]);
    $held = EntityWriter::honourRow(Honour::query()->where('edition_id', pclId('Q770000404'))->firstOrFail());
    app(EntityWriter::class)->replaceHonours(pclId('Q770000404'), [$held, [...$held, 'winner_id' => pclId(PCL_OTHERLAND)]]);

    expect(Honour::query()->where('edition_id', pclId('Q770000404'))->count())->toBe(2)
        ->and(pclTexts(pclCandidate('Q770000100'), 'title'))->toBe([]);
});

it('decides who is in the pool by passes()', function (int $sitelinks, ?int $lastYear, bool $bigClub, int $caps, bool $passes) {
    $rule = ['career_from' => 2000, 'min_caps' => 30, 'club_competition_types' => ['league', 'continental'], 'any_era_sitelinks' => 90];

    expect(PersonClues::passes($sitelinks, $lastYear, $bigClub, $caps, $rule))->toBe($passes);
})->with([
    'a career that ends before the year' => [70, 1999, true, 99, false],
    'the career year itself' => [70, 2000, true, 0, true],
    'no big club and 29 caps' => [70, 2010, false, 29, false],
    'no big club and 30 caps' => [70, 2010, false, 30, true],
    'a big club and no caps' => [70, 2010, true, 0, true],
    'no year of any spell' => [70, null, true, 99, false],
    '90 sitelinks in any era' => [90, 1960, false, 0, true],
    '89 sitelinks in any era' => [89, 1960, false, 0, false],
    '90 sitelinks and no spell' => [90, null, false, 0, true],
]);

/**
 * Four clubs, one of them (Beta United) in a match of a Champions League edition, and persons with a career that ends
 * in 2010 at that club (Ada), at a club that played no match (Bea, Cat, Dee, Eve), with 30 caps (Cat), 29 (Dee), in
 * 1999 (Eve), a person with 90 sitelinks whose career ended in 1970 (Fay) and one whose spell is still open (Gus).
 */
function pclPoolSync(): void
{
    $match = pclMatch('champions_league', '2016-17', '2016-09-14', PCL_BETA, PCL_ALPHA, 100);
    pclSync([
        'people' => [
            pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_BETA, '2005', '2010')]),
            pclPerson('Q770000101', 'Bea Winger', [pclSpell(PCL_GAMMA, '2005', '2010')]),
            pclPerson('Q770000102', 'Cat Keeper', [pclSpell(PCL_GAMMA, '2005', '2010'), pclSpell(PCL_TESTLAND, '2005', '2010', 30, 0)]),
            pclPerson('Q770000103', 'Dee Back', [pclSpell(PCL_GAMMA, '2005', '2010'), pclSpell(PCL_TESTLAND, '2005', '2010', 29, 0)]),
            pclPerson('Q770000104', 'Eve Loner', [pclSpell(PCL_BETA, '1990', '1999')]),
            pclPerson('Q770000105', 'Fay Legend', [pclSpell(PCL_GAMMA, '1960', '1970')], sitelinks: 90, born: '1940-01-01'),
            pclPerson('Q770000106', 'Gus Newcomer', [pclSpell(PCL_BETA, '2003', null)]),
        ],
        'openfootball/matches' => [$match],
    ]);
}

/** @return list<string> the QIDs of the candidates */
function pclPool(): array
{
    return array_map(fn (StepCandidate $candidate): string => $candidate->qid, pclCandidates());
}

it('gives a candidate only to a person who passes the pool rule', function () {
    pclPoolSync();
    pclRule(['career_from' => 2000, 'min_caps' => 30, 'any_era_sitelinks' => 90]);

    // Ada: a big club. Bea: none. Cat: 30 caps. Dee: 29. Eve: ended 1999. Fay: 90 sitelinks. Gus: open spell from 2003.
    expect(pclPool())->toBe(['Q770000100', 'Q770000102', 'Q770000105', 'Q770000106']);
});

it('takes a big club from the competition types of the config only', function () {
    pclPoolSync();

    pclRule(['career_from' => 2000, 'min_caps' => 30, 'any_era_sitelinks' => 90, 'club_competition_types' => ['league']]);
    expect(pclPool())->toBe(['Q770000102', 'Q770000105']);

    pclRule(['career_from' => 2000, 'min_caps' => 30, 'any_era_sitelinks' => 90, 'club_competition_types' => ['continental']]);
    expect(pclPool())->toBe(['Q770000100', 'Q770000102', 'Q770000105', 'Q770000106']);
});

it('reads the career year and the caps from usable spells only', function () {
    pclSync(['people' => [
        // The newest spell ended in 2010 but is longer than 30 years: it is no spell.
        pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_ALPHA, '1970', '2001'), pclSpell(PCL_TESTLAND, '1960', '1990', 99, 0)], born: '1950-01-01'),
        pclPerson('Q770000101', 'Bea Winger', [pclSpell(PCL_ALPHA, '1990', '1999'), pclSpell(PCL_TESTLAND, '1995', '2005', 40, 0)]),
    ]]);
    pclRule(['career_from' => 2000, 'min_caps' => 30, 'any_era_sitelinks' => 90]);

    expect(pclPool())->toBe(['Q770000101']);
});
