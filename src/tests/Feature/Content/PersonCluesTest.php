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
use App\Models\Goal;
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

/** @return list<string> the types of every clue of the candidate */
function pclTypes(StepCandidate $candidate): array
{
    return array_map(fn (Clue $clue): string => $clue->type, $candidate->clues);
}

/**
 * A player (Q770000100) with a fact for every row of the ladder: spells at five clubs and two national teams, a squad
 * of the 2018 World Cup, a goal in the 2014 World Cup final and two in a 2018 group match. The best known club is Beta
 * United (the 2010-12 spell), Alpha to Gamma is a pair (2006), Echo scored 7 league goals and Delta is the plain club.
 */
function pclStriker(): void
{
    $person = 'Q770000100';
    $first = pclMatch('champions_league', '2016-17', '2016-09-14', PCL_BETA, PCL_ALPHA, 100);
    $final = [...pclMatch('world_cup', '2014', '2014-07-13', PCL_TESTLAND, PCL_OTHERLAND, 500), 'round' => 'Final'];
    $cup = pclMatch('world_cup', '2018', '2018-06-15', PCL_TESTLAND, PCL_OTHERLAND, 400);

    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [
            pclSpell(PCL_ALPHA, '2004', '2006', 50, 12),
            pclSpell(PCL_GAMMA, '2006', '2008'),
            pclSpell(PCL_ECHO, '2008', '2010', 40, 7),
            pclSpell(PCL_BETA, '2010-07-01', '2012-06-30', 200, 1001),
            pclSpell(PCL_DELTA, '2014', '2016', 10, 3),
            pclSpell(PCL_TESTLAND, '2007', '2018', 104, 45),
            pclSpell(PCL_OTHERLAND, '2005', '2006', 5, 2),
        ])],
        // The Champions League squad of a club names no nation: no shirt clue comes of it.
        'openfootball/squads' => [
            pclSquad('world_cup', '2018', PCL_TESTLAND, $person, 10, 1),
            pclSquad('champions_league', '2016-17', PCL_BETA, $person, 7, 2),
        ],
        'openfootball/matches' => [$first, $final, $cup],
        'openfootball/goals' => [
            pclGoal($first, PCL_BETA, $person, 10, 101),
            pclGoal($final, PCL_TESTLAND, $person, 10, 501),
            pclGoal($cup, PCL_TESTLAND, $person, 12, 401),
            pclGoal($cup, PCL_TESTLAND, $person, 40, 402),
        ],
    ]);
}

it('makes every row of the player ladder with its exact text, one clue per type', function () {
    pclStriker();

    $candidate = pclCandidate('Q770000100');

    expect([$candidate->kind, $candidate->qid, $candidate->name, $candidate->sitelinks, $candidate->aliases, $candidate->nation, $candidate->tags])
        ->toBe(['player', 'Q770000100', 'Ada Striker', 60, ['Ada Striker'], 'Q770000001', []])
        ->and(pclClues($candidate))->toBe([
            ['shirt', 1, 'Wore number 10 for Testland at the 2018 FIFA World Cup'],
            ['final_goal', 2, 'Scored in the final of the 2014 FIFA World Cup'],
            ['two_clubs', 4, 'Played for Alpha Town and Gamma City in 2006'],
            ['club_goals', 5, 'Scored 7 league goals for Echo Wanderers from 2008 to 2010'],
            ['club', 6, 'Played for Delta Rovers from 2014 to 2016'],
            ['born', 7, 'Born in 1987'],
            ['position', 8, 'Played as a forward'],
            ['best_club', 11, 'Played for Beta United from 2010 to 2012'],
        ])
        // The nation is named once (the shirt clue): no tournament goals, no international, no title; the old types are gone.
        ->and(pclTypes($candidate))->each->not->toBeIn(['tournament_goals', 'international', 'caps', 'title', 'league_goals', 'nt_goals'])
        ->and(array_unique(pclTypes($candidate)))->toHaveCount(count($candidate->clues));
});

it('names the fact, the keys and the match of each clue', function () {
    pclStriker();

    expect(array_map(fn (Clue $clue): array => [$clue->type, $clue->fact, $clue->keys, $clue->match], pclCandidate('Q770000100')->clues))->toBe([
        ['shirt', 'edition:Q770000404', ['edition:Q770000404', 'entity:Q770000001'],
            ['rule' => 'shirt', 'edition' => 'Q770000404', 'team' => 'Q770000001', 'number' => 10]],
        ['final_goal', 'final_goal:Q770000405', ['edition:Q770000405'], ['rule' => 'final_goal', 'edition' => 'Q770000405']],
        ['two_clubs', 'two_clubs:'.PCL_ALPHA.':'.PCL_GAMMA, ['entity:'.PCL_ALPHA, 'entity:'.PCL_GAMMA],
            ['rule' => 'two_clubs', 'first' => PCL_ALPHA, 'second' => PCL_GAMMA, 'year' => 2006]],
        ['club_goals', 'club:'.PCL_ECHO, ['entity:'.PCL_ECHO],
            ['rule' => 'club_goals', 'club' => PCL_ECHO, 'from' => 2008, 'to' => 2010, 'goals' => 7]],
        ['club', 'club:'.PCL_DELTA, ['entity:'.PCL_DELTA], ['rule' => 'club_spell', 'club' => PCL_DELTA, 'from' => 2014, 'to' => 2016]],
        ['born', 'born', [], null],
        ['position', 'position', [], null],
        ['best_club', 'club:'.PCL_BETA, ['entity:'.PCL_BETA], ['rule' => 'club_spell', 'club' => PCL_BETA, 'from' => 2010, 'to' => 2012]],
    ]);
});

it('records the sitelinks of the entity a clue names and the entities it tags', function () {
    pclStriker();

    expect(array_map(fn (Clue $clue): array => [$clue->type, $clue->sitelinks, $clue->tags], pclCandidate('Q770000100')->clues))->toBe([
        ['shirt', 40, ['Q19317', PCL_TESTLAND, 'Q770000001']],
        ['final_goal', 25, ['Q19317']],
        ['two_clubs', 30, [PCL_ALPHA, PCL_GAMMA]],
        ['club_goals', 30, [PCL_ECHO]],
        ['club', 40, [PCL_DELTA]],
        ['born', 0, []],
        ['position', 0, []],
        ['best_club', 90, [PCL_BETA]],
    ]);
});

it('cites the rows and columns each clue stands on', function () {
    pclStriker();

    $sources = [];
    foreach (pclCandidate('Q770000100')->clues as $clue) {
        $sources[$clue->type] = $clue->sources;
    }
    $spell = fn (int $n): array => ['url' => 'https://www.wikidata.org/wiki/Q770000100', 'note' => "Wikidata P54: Q770000100\$spell-$n, retrieved 2026-12-01"];
    $column = fn (string $property): array => [['url' => 'https://www.wikidata.org/wiki/Q770000100', 'note' => "Wikidata $property: Q770000100"]];
    $cl = 'https://github.com/openfootball/champions-league/blob/abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef';
    $wc = 'https://github.com/openfootball/worldcup/blob/25260b1d629c74ade80b5724b0b7e21cd1104458';

    expect($sources['club'])->toBe([$spell(5)])
        ->and($sources['best_club'])->toBe([$spell(4)])
        ->and($sources['club_goals'])->toBe([$spell(3)])
        // Both spells; the assembler writes the first one.
        ->and($sources['two_clubs'])->toBe([$spell(1), $spell(2)])
        ->and($sources['born'])->toBe($column('P569'))
        ->and($sources['position'])->toBe($column('P413'))
        ->and($sources['shirt'])->toBe([
            ['url' => "$wc/more/2018_squads.txt#L1", 'note' => 'openfootball squad: '.PCL_WC.':more/2018_squads.txt#L1, retrieved 2026-12-01'],
        ])
        ->and($sources['final_goal'])->toBe([
            ['url' => "$cl/2014/cup.txt#L501", 'note' => 'openfootball goal: '.PCL_CL.':2014/cup.txt#L501, retrieved 2026-12-01'],
        ]);
});

it('takes edition clues only from editions that ended before the as-of year, the nation falling through the slots', function () {
    pclStriker();

    // The 2018 edition has not ended in 2018: no shirt, and its goals are no clue either, so the caps name the nation.
    $in2018 = pclCandidate('Q770000100', 2018);
    $without = pclCandidate('Q770000100', null);

    expect(pclTexts($in2018, 'shirt'))->toBe([])
        ->and(pclTexts($in2018, 'tournament_goals'))->toBe([])
        ->and(pclTexts($in2018, 'final_goal'))->toBe(['Scored in the final of the 2014 FIFA World Cup'])
        ->and(pclTexts($in2018, 'international'))->toBe(['Won 104 caps and scored 45 goals for Testland'])
        ->and(pclTexts(pclCandidate('Q770000100', 2014), 'final_goal'))->toBe([])
        ->and(pclTexts($without, 'shirt'))->toBe([])
        ->and(pclTexts($without, 'final_goal'))->toBe([])
        ->and(pclTexts($without, 'international'))->toBe(['Won 104 caps and scored 45 goals for Testland']);
});

it('names the nation in one clue: the title, else the shirt, else the tournament goals, else the caps', function () {
    $person = 'Q770000100';
    $final18 = [...pclMatch('world_cup', '2018', '2018-07-15', PCL_TESTLAND, PCL_OTHERLAND, 400), 'round' => 'Final'];
    $final14 = [...pclMatch('world_cup', '2014', '2014-07-13', PCL_TESTLAND, PCL_OTHERLAND, 500), 'round' => 'Final'];
    pclSync([
        'editions' => pclTitleEditions(),
        'people' => [pclPerson($person, 'Ada Striker', [pclSpell(PCL_TESTLAND, '2007', '2019', 104, 45)])],
        'openfootball/squads' => [
            pclSquad('world_cup', '2014', PCL_TESTLAND, $person, 5, 1),
            pclSquad('world_cup', '2018', PCL_TESTLAND, $person, 10, 2),
        ],
        'openfootball/matches' => [$final18, $final14],
        'openfootball/goals' => [pclGoal($final18, PCL_TESTLAND, $person, 12, 401), pclGoal($final14, PCL_TESTLAND, $person, 30, 501)],
    ]);

    $candidate = pclCandidate($person);

    // Testland won both finals. The final-goal clue (rank 2) takes the best known one, 2018; the title, the only clue
    // that names the nation, takes the other edition.
    expect(pclClues($candidate))->toBe([
        ['final_goal', 2, 'Scored in the final of the 2018 FIFA World Cup'],
        ['born', 7, 'Born in 1987'],
        ['position', 8, 'Played as a forward'],
        ['title', 10, 'Won the 2014 FIFA World Cup with Testland, wearing number 5'],
    ]);
});

it('gives the shirt of the least known edition with a number, a tie going to the lower QID number', function () {
    $person = 'Q770000100';
    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [])],
        'openfootball/squads' => [pclSquad('world_cup', '2014', PCL_TESTLAND, $person, 5, 1), pclSquad('world_cup', '2018', PCL_TESTLAND, $person, 10, 2)],
    ]);

    expect(pclTexts(pclCandidate($person), 'shirt'))->toBe(['Wore number 5 for Testland at the 2014 FIFA World Cup']);

    // Both editions have 25 sitelinks: the lower QID number is the 2018 one's.
    pclSync([
        'editions' => [
            pclEdition('Q770000404', 'Q19317', '2018', 25), pclEdition('Q770000405', 'Q19317', '2014', 25),
        ],
        'people' => [pclPerson($person, 'Ada Striker', [])],
        'openfootball/squads' => [pclSquad('world_cup', '2014', PCL_TESTLAND, $person, 5, 1), pclSquad('world_cup', '2018', PCL_TESTLAND, $person, 10, 2)],
    ]);

    expect(pclTexts(pclCandidate($person), 'shirt'))->toBe(['Wore number 10 for Testland at the 2018 FIFA World Cup']);
});

it('makes a tournament goals clue when there is no shirt clue and cites the first of the rows', function () {
    $person = 'Q770000100';
    $cup = pclMatch('world_cup', '2018', '2018-06-15', PCL_TESTLAND, PCL_OTHERLAND, 400);
    $cupAgain = pclMartjMatch($cup, 9000);
    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [pclSpell(PCL_TESTLAND, '2007', '2018', 104, 45)])],
        'openfootball/matches' => [$cup],
        'openfootball/goals' => [pclGoal($cup, PCL_TESTLAND, $person, 12, 401), pclGoal($cup, PCL_TESTLAND, $person, 40, 402), pclGoal($cup, PCL_OTHERLAND, $person, 70, 403, true)],
        'martj42/matches' => [$cupAgain],
        'martj42/goals' => [
            pclMartjGoal($cupAgain, PCL_TESTLAND, $person, 12, 9001),
            pclMartjGoal($cupAgain, PCL_TESTLAND, $person, 40, 9002),
            pclMartjGoal($cupAgain, PCL_OTHERLAND, $person, 70, 9003, true),
        ],
    ]);

    $clues = pclCandidate($person)->clues;
    $goals = array_values(array_filter($clues, fn (Clue $clue): bool => $clue->type === 'tournament_goals'));
    $cl = 'https://github.com/openfootball/champions-league/blob/abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef';
    $martj = 'https://github.com/martj42/international_results/blob/ca84241bb3eed854a1956a2fab442fe4daad40dd';

    // Two rows, each given by both sources; the row with the smallest ref is cited, the own goal not counted; the caps
    // clue is not made, the goals clue names the nation.
    expect($goals)->toHaveCount(1)
        ->and([$goals[0]->rank, $goals[0]->text, $goals[0]->fact, $goals[0]->keys, $goals[0]->match, $goals[0]->sitelinks, $goals[0]->tags])->toBe([
            3, 'Scored 2 goals for Testland at the 2018 FIFA World Cup', 'edition:Q770000404', ['edition:Q770000404', 'entity:Q770000001'],
            ['rule' => 'tournament_goals', 'edition' => 'Q770000404', 'team' => 'Q770000001', 'goals' => 2], 40, ['Q19317', PCL_TESTLAND, 'Q770000001'],
        ])
        ->and($goals[0]->sources)->toBe([
            ['url' => "$cl/2018/cup.txt#L401", 'note' => 'openfootball goal: '.PCL_CL.':2018/cup.txt#L401, retrieved 2026-12-01 (1 of 2 rows)'],
            ['url' => "$martj/goalscorers.csv#L9001", 'note' => 'martj42/international_results goal: '.PCL_MARTJ.':goalscorers.csv#L9001, retrieved 2026-12-01 (1 of 2 rows)'],
        ])
        ->and(pclTexts(pclCandidate($person), 'international'))->toBe([])
        ->and(pclTexts(pclCandidate($person), 'caps'))->toBe([]);
});

it('makes the caps clue for a player with neither a title, a shirt nor tournament goals', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_TESTLAND, '2007', '2018', 104, 45)])]]);

    $clue = pclCandidate('Q770000100')->clues[2];

    expect([$clue->type, $clue->rank, $clue->text, $clue->fact, $clue->keys, $clue->match, $clue->sitelinks, $clue->tags])->toBe([
        'international', 9, 'Won 104 caps and scored 45 goals for Testland', 'caps:'.PCL_TESTLAND, ['entity:Q770000001'], null, 70, [PCL_TESTLAND, 'Q770000001'],
    ]);
});

it('skips an edition whose goals the sources disagree on, and a goalkeeper with more than 5', function () {
    $person = 'Q770000100';
    $old = pclMatch('world_cup', '2014', '2014-06-15', PCL_TESTLAND, PCL_OTHERLAND, 100);
    $new = pclMatch('world_cup', '2018', '2018-06-15', PCL_TESTLAND, PCL_OTHERLAND, 200);
    $oldAgain = pclMartjMatch($old, 9000);
    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [])],
        'openfootball/matches' => [$old, $new],
        'openfootball/goals' => [pclGoal($old, PCL_TESTLAND, $person, 12, 101), pclGoal($old, PCL_TESTLAND, $person, 30, 102), pclGoal($new, PCL_TESTLAND, $person, 50, 201)],
        'martj42/matches' => [$oldAgain],
        // The second goal of 2014 agrees, the first has another minute: the reconciler writes it as conflicting.
        'martj42/goals' => [pclMartjGoal($oldAgain, PCL_TESTLAND, $person, 80, 9001), pclMartjGoal($oldAgain, PCL_TESTLAND, $person, 30, 9002)],
    ]);

    expect(pclTexts(pclCandidate($person), 'tournament_goals'))->toBe(['Scored 1 goal for Testland at the 2018 FIFA World Cup']);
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
    '5 goals' => [5, ['Scored 5 goals for Testland at the 2018 FIFA World Cup']],
    '6 goals' => [6, []],
]);

it('counts no tournament goals for a club', function () {
    $match = pclMatch('champions_league', '2016-17', '2016-09-14', PCL_BETA, PCL_ALPHA, 100);
    pclSync([
        'people' => [pclPerson('Q770000100', 'Ada Striker', [])],
        'openfootball/matches' => [$match],
        'openfootball/goals' => [pclGoal($match, PCL_BETA, 'Q770000100', 10, 101)],
    ]);

    expect(pclTexts(pclCandidate('Q770000100'), 'tournament_goals'))->toBe([]);
});

it('makes a final goal clue at the best known edition whose final the player scored in', function () {
    $person = 'Q770000100';
    $final14 = [...pclMatch('world_cup', '2014', '2014-07-13', PCL_TESTLAND, PCL_OTHERLAND, 100), 'round' => 'Final'];
    $final18 = [...pclMatch('world_cup', '2018', '2018-07-15', PCL_TESTLAND, PCL_OTHERLAND, 200), 'round' => 'Final'];
    $group = pclMatch('champions_league', '2016-17', '2016-09-14', PCL_BETA, PCL_ALPHA, 300);
    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [])],
        'openfootball/matches' => [$final14, $final18, $group],
        'openfootball/goals' => [
            pclGoal($final14, PCL_TESTLAND, $person, 12, 101),
            // An own goal is no goal scored; a group match is no final.
            pclGoal($final18, PCL_TESTLAND, $person, 30, 201, true),
            pclGoal($group, PCL_BETA, $person, 10, 301),
        ],
    ]);

    expect(pclTexts(pclCandidate($person), 'final_goal'))->toBe(['Scored in the final of the 2014 FIFA World Cup']);

    pclSync([
        'people' => [pclPerson($person, 'Ada Striker', [])],
        'openfootball/matches' => [$final14, $final18],
        'openfootball/goals' => [pclGoal($final14, PCL_TESTLAND, $person, 12, 101), pclGoal($final18, PCL_TESTLAND, $person, 30, 201)],
    ]);

    // 2018 has the most sitelinks (40 against 25).
    expect(pclTexts(pclCandidate($person), 'final_goal'))->toBe(['Scored in the final of the 2018 FIFA World Cup']);

    Goal::query()->update(['confirmation' => Confirmation::Conflicting->value]);

    expect(pclTexts(pclCandidate($person), 'final_goal'))->toBe([]);
});

it('gives only the best known club of a player with spells at one club', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_ALPHA, '2004', '2006')], born: null, position: null)]]);

    expect(pclClues(pclCandidate('Q770000100')))->toBe([['best_club', 11, 'Played for Alpha Town from 2004 to 2006']]);
});

// A club is named once: the best known club is kept for the last clue, so a player with one club gets no league goals clue.
it('keeps the best known club for the best club clue', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_BETA, '2004', '2006', 50, 12)])]]);

    expect(array_map(fn (Clue $clue): array => [$clue->type, $clue->rank, $clue->fact], pclCandidate('Q770000100')->clues))->toBe([
        ['born', 7, 'born'],
        ['position', 8, 'position'],
        ['best_club', 11, 'club:'.PCL_BETA],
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

it('offers one plain club, the least known one but the best known, and the best known club', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_ALPHA, '2000', '2001'),
        pclSpell(PCL_BETA, '2002', '2003'),
        pclSpell(PCL_GAMMA, '2004', '2005'),
        pclSpell(PCL_DELTA, '2006', '2007'),
        pclSpell(PCL_ECHO, '2008', '2009'),
    ])]]);

    expect(pclClues(pclCandidate('Q770000100')))->toBe([
        ['club', 6, 'Played for Alpha Town from 2000 to 2001'],
        ['born', 7, 'Born in 1987'],
        ['position', 8, 'Played as a forward'],
        ['best_club', 11, 'Played for Beta United from 2002 to 2003'],
    ]);
});

it('makes a two clubs clue from a spell that ends the year the next starts, never with the best known club', function () {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_ALPHA, '2000', '2002'),
        pclSpell(PCL_GAMMA, '2002', '2004'),
        pclSpell(PCL_DELTA, '2004', '2006'),
        pclSpell(PCL_BETA, '2006', '2008'),
        pclSpell(PCL_ECHO, '2008', null),
    ])]]);

    $clues = pclCandidate('Q770000100')->clues;
    $pair = array_values(array_filter($clues, fn (Clue $clue): bool => $clue->type === 'two_clubs'));

    // Alpha to Gamma (2002) is the less known pair (Gamma 30 against Delta 40); Delta to Beta and Beta to Echo name the
    // best known club.
    expect($pair)->toHaveCount(1)
        ->and([$pair[0]->rank, $pair[0]->text, $pair[0]->sitelinks])->toBe([4, 'Played for Alpha Town and Gamma City in 2002', 30])
        ->and(pclTexts(pclCandidate('Q770000100'), 'club'))->toBe(['Played for Delta Rovers from 2004 to 2006']);
});

it('uses single, confirmed and unclassified facts and none a conflicting row contradicts', function () {
    $person = 'Q770000100';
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
    ]);
    pclConfirm($person, 2000, Confirmation::Conflicting);
    pclConfirm($person, 1998, Confirmation::Conflicting);
    pclConfirm($person, 2003, null);
    pclConfirm($person, 2007, Confirmation::Confirmed);
    Squad::query()->where('shirt_number', 4)->update(['confirmation' => Confirmation::Conflicting->value]);

    $candidate = pclCandidate($person);

    // The spell of 2001 overlaps the conflicting one of 2000 at the same club, the one of 2008 does not. The 2014 World
    // Cup sorts first (25 sitelinks), but its squad row is conflicting.
    expect(pclClues($candidate))->toBe([
        ['shirt', 1, 'Wore number 6 for Testland at the 2018 FIFA World Cup'],
        ['club', 6, 'Played for Alpha Town from 2008 to 2009'],
        ['born', 7, 'Born in 1987'],
        ['position', 8, 'Played as a forward'],
        ['best_club', 11, 'Played for Beta United in 2007'],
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
    expect(pclTexts($candidate, 'club'))->toBe(['Played for Alpha Town from 2005 to 2006'])
        ->and(pclTexts($candidate, 'best_club'))->toBe(['Played for Gamma City from 1987 to 1999'])
        ->and(pclTexts($candidate, 'club_goals'))->toBe([]);
});

// A wrong year at the source, such as 53 years at Adana Demirspor, makes a spell nobody had.
it('uses no spell longer than 30 years', function (string $end, bool $used) {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_BETA, '1990', $end, 100, 12),
        pclSpell(PCL_TESTLAND, '1990', $end, 100, 12),
    ], born: '1970')]]);

    $candidate = pclCandidate('Q770000100');

    expect([pclTexts($candidate, 'best_club'), pclTexts($candidate, 'international'), $candidate->nation])
        ->toBe($used
            ? [["Played for Beta United from 1990 to $end"], ['Won 100 caps and scored 12 goals for Testland'], 'Q770000001']
            : [[], [], null]);
})->with(['30 years' => ['2020', true], '31 years' => ['2021', false]]);

it('makes a league goals clue only for the one spell at a club, once it ended and started', function () {
    pclSync(['people' => [
        pclPerson('Q770000100', 'Ada Striker', [
            pclSpell(PCL_ALPHA, '2000', '2001', 20, 5),
            pclSpell(PCL_ALPHA, '2008', null),
            pclSpell(PCL_ECHO, '2002', '2005', 1100, 1001),
            pclSpell(PCL_GAMMA, '2006', null, null, 7),
            pclSpell(PCL_DELTA, '2004', '2005', null, 0),
        ]),
        pclPerson('Q770000101', 'Bea Winger', [pclSpell(PCL_ALPHA, '2001', '2002', 30, 1), pclSpell(PCL_GAMMA, '2005', '2006')]),
        // A spell without a start year gives no clue at all.
        pclPerson('Q770000102', 'Cat Keeper', [pclSpell(PCL_ALPHA, null, '2002', 30, 1), pclSpell(PCL_GAMMA, '2005', '2006')]),
    ]]);

    // Alpha has two spells, Gamma's is open, Delta's has no goals; Delta, the best known closed club, is kept for the
    // last clue.
    expect(pclTexts(pclCandidate('Q770000100'), 'club_goals'))->toBe(['Scored 1,001 league goals for Echo Wanderers from 2002 to 2005'])
        ->and(pclTexts(pclCandidate('Q770000100'), 'club'))->toBe(['Played for Alpha Town from 2000 to 2001'])
        ->and(pclTexts(pclCandidate('Q770000100'), 'best_club'))->toBe(['Played for Delta Rovers from 2004 to 2005'])
        ->and(pclTexts(pclCandidate('Q770000101'), 'club_goals'))->toBe(['Scored 1 league goal for Alpha Town from 2001 to 2002'])
        ->and(pclTexts(pclCandidate('Q770000102'), 'club_goals'))->toBe([]);
});

// Wikidata holds goal counts that cannot be true, such as 571 goals in 61 games.
it('states a goal count only when it can be true of the player', function (?string $position, ?int $apps, int $goals, bool $stated) {
    pclSync(['people' => [pclPerson('Q770000100', 'Ada Striker', [
        pclSpell(PCL_BETA, '2000', '2003'),
        pclSpell(PCL_ALPHA, '2004', '2006', $apps, $goals),
        pclSpell(PCL_TESTLAND, '2007', '2010', $apps, $goals),
    ], position: $position)]]);

    $candidate = pclCandidate('Q770000100');

    expect(pclTexts($candidate, 'club_goals'))->toBe($stated ? ["Scored $goals league goals for Alpha Town from 2004 to 2006"] : [])
        ->and(pclTexts($candidate, 'international'))->toBe($stated ? ["Won $apps caps and scored $goals goals for Testland"] : [])
        ->and(pclTexts($candidate, 'caps'))->toBe(! $stated && $apps !== null ? ["Won $apps caps for Testland"] : []);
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
        pclSpell(PCL_BETA, '1995', '1999'),
        pclSpell(PCL_ALPHA, '2000', '2001', 10, 30),
        pclSpell(PCL_GAMMA, '2002', '2003', 40, 12),
    ])]]);

    expect(pclTexts(pclCandidate('Q770000100'), 'club_goals'))->toBe(['Scored 12 league goals for Gamma City from 2002 to 2003'])
        ->and(pclTexts(pclCandidate('Q770000100'), 'club'))->toBe(['Played for Alpha Town from 2000 to 2001']);
});

it('takes the nation and the caps from the national team spell with the most caps', function () {
    pclSync(['people' => [
        pclPerson('Q770000100', 'Ada Striker', [pclSpell(PCL_OTHERLAND, '2001', '2002', 1, 1), pclSpell(PCL_TESTLAND, '2000', '2001')]),
        // Still in the team: the nation counts, the caps do not.
        pclPerson('Q770000101', 'Bea Winger', [pclSpell(PCL_TESTLAND, '2015', null, 30, 4), pclSpell(PCL_OTHERLAND, '2001', '2002', 2, 1)]),
        // Two spells at the same team: neither holds all the caps.
        pclPerson('Q770000102', 'Cat Keeper', [pclSpell(PCL_TESTLAND, '1990', '1992', 20, 2), pclSpell(PCL_TESTLAND, '1996', '1998', 10, 1)]),
        // As many caps for both: the lower QID number; no goals, so the caps only.
        pclPerson('Q770000103', 'Dee Back', [pclSpell(PCL_OTHERLAND, '1990', '1992', 8, 0), pclSpell(PCL_TESTLAND, '1996', '1998', 8, 0)]),
        pclPerson('Q770000104', 'Eve Loner', [pclSpell(PCL_ALPHA, '1990', '1992')]),
    ]]);

    $striker = pclCandidate('Q770000100');
    $winger = pclCandidate('Q770000101');
    $keeper = pclCandidate('Q770000102');
    $back = pclCandidate('Q770000103');

    expect([$striker->nation, pclTexts($striker, 'international'), pclTexts($striker, 'caps')])
        ->toBe(['Q770000002', ['Won 1 cap and scored 1 goal for Otherland'], []])
        ->and([$winger->nation, pclTexts($winger, 'international'), pclTexts($winger, 'caps')])->toBe(['Q770000001', [], []])
        ->and([$keeper->nation, pclTexts($keeper, 'international'), pclTexts($keeper, 'caps')])->toBe(['Q770000001', [], []])
        ->and([$back->nation, pclTexts($back, 'international'), pclTexts($back, 'caps')])->toBe(['Q770000001', [], ['Won 8 caps for Testland']])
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
        ->and([$title[0]->rank, $title[0]->text, $title[0]->fact, $title[0]->keys, $title[0]->match, $title[0]->sitelinks, $title[0]->tags])
        ->toBe([
            10, 'Won the 2018 FIFA World Cup with Testland, wearing number 10', 'title:Q770000404', ['edition:Q770000404', 'entity:Q770000001'],
            ['rule' => 'title', 'edition' => 'Q770000404', 'team' => 'Q770000001', 'number' => 10], 40, ['Q19317', PCL_TESTLAND, 'Q770000001'],
        ])
        ->and($title[0]->sources)->toBe([
            ['url' => "$wc/more/2018_squads.txt#L2", 'note' => 'openfootball squad: '.PCL_WC.':more/2018_squads.txt#L2, retrieved 2026-12-01'],
            ['url' => 'https://www.wikidata.org/wiki/Q770000404', 'note' => 'Wikidata P1346: Q770000404$winner, retrieved 2026-12-01'],
        ])
        // The title names the nation, so no shirt clue; a squad of the other team, which did not win, gives a shirt clue.
        ->and(pclTexts(pclCandidate('Q770000100'), 'shirt'))->toBe([])
        ->and(pclTexts(pclCandidate('Q770000101'), 'title'))->toBe([])
        ->and(pclTexts(pclCandidate('Q770000101'), 'shirt'))->toBe(['Wore number 4 for Otherland at the 2018 FIFA World Cup']);
});

it('leaves the number out of a title clue when the squad row has none', function () {
    pclSync([
        'editions' => pclTitleEditions(),
        'people' => [pclPerson('Q770000100', 'Ada Striker', [])],
        'openfootball/squads' => [pclSquad('world_cup', '2018', PCL_TESTLAND, 'Q770000100', null, 1)],
    ]);

    $title = array_values(array_filter(pclCandidate('Q770000100')->clues, fn (Clue $clue): bool => $clue->type === 'title'));

    expect([$title[0]->text, $title[0]->match])->toBe([
        'Won the 2018 FIFA World Cup with Testland', ['rule' => 'title', 'edition' => 'Q770000404', 'team' => 'Q770000001'],
    ]);
});

it('makes no title clue for an edition that has not ended or whose squad row is conflicting', function () {
    pclSync([
        'editions' => pclTitleEditions(),
        'people' => [pclPerson('Q770000100', 'Ada Striker', [])],
        'openfootball/squads' => [pclSquad('world_cup', '2018', PCL_TESTLAND, 'Q770000100', 10, 1)],
    ]);

    expect(pclTexts(pclCandidate('Q770000100'), 'title'))->toBe(['Won the 2018 FIFA World Cup with Testland, wearing number 10'])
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
