<?php

use App\Catalogue\Identity\NameForms;
use App\Content\Generation\StepAliases;
use App\Content\Generation\StepByStepFile;
use App\Enums\Confirmation;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\Stage;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Goal;
use App\Models\Puzzle;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Database\Seeders\StepByStepGeneratedSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// content:generate-step-by-step, from a fixture snapshot written here and synced with catalogue:sync, with one puzzle
// of every kind of answer: the player Ada Striker, the club Beta United FC, the nation Testland, Harbour Stadium and
// the Champions League. The hand-written puzzles come from the fixture content pack.

beforeEach(function () {
    config([
        'content.path' => ContentPackFixture::DIR.'/valid',
        // The thresholds and tiers of this file, whatever the live ones are.
        'content.step_by_step' => [
            'min_sitelinks' => ['player' => 50, 'club' => 50, 'nation' => 60, 'stadium' => 30, 'competition' => 80],
            'tiers' => ['player' => [100, 70], 'club' => [100, 70], 'nation' => [90, 75], 'stadium' => [60, 45], 'competition' => [100, 80]],
            'max_per_type' => 2,
            'stadium' => ['rate_by_home_club' => true],
            'player' => ['career_from' => 2000, 'min_caps' => 30, 'club_competition_types' => ['league', 'continental'], 'any_era_sitelinks' => 90],
        ],
    ]);
});

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/footy-sbs-gen-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

const SBG_OPENFOOTBALL = 'openfootball/champions-league@abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef';
const SBG_MARTJ42 = 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd';

const SBG_PLAYER = 'Q770000100';
const SBG_ALPHA = 'Q770000201';
const SBG_BETA = 'Q770000202';
const SBG_GAMMA = 'Q770000203';
const SBG_DELTA = 'Q770000204';
const SBG_ECHO = 'Q770000205';
const SBG_FOXTROT = 'Q770000206';
const SBG_GOLF = 'Q770000207';
const SBG_HOTEL = 'Q770000208';
const SBG_TESTLAND = 'Q770000001';
const SBG_TESTLAND_TEAM = 'Q770000301';
const SBG_OTHERLAND_TEAM = 'Q770000302';
const SBG_STADIUM = 'Q770000501';

const SBG_KEYS = ['player-q770000100', 'club-q770000202', 'nation-q770000001', 'stadium-q770000501', 'competition-q18756'];

/** The seven steps of every puzzle of the fixture, hardest first. */
const SBG_STEPS = [
    'player-q770000100' => [
        'Born in 1987',
        'Played as a forward',
        'Scored 1 goal at the 2016-17 UEFA Champions League',
        'Scored 1 goal at the 2018 FIFA World Cup',
        // The league goals state league_goals:Alpha, a fact of their own, so "Played for Alpha Town" (club:Alpha) stays.
        // Three clues are of type club (Alpha, Gamma, Beta), more than the cap of 2: the first and the last stay.
        'Scored 8 league goals for Alpha Town',
        'Played for Alpha Town from 2004 to 2006',
        'Played for Beta United FC from 2006 to 2012',
    ],
    // Of eight clues: the city is cut.
    'club-q770000202' => [
        'Ada Striker played for them from 2006 to 2012',
        'Founded in 1901',
        'Won the 2015-16 UEFA Champions League',
        'Won the 2017-18 UEFA Champions League',
        'A club from Testland',
        'Plays its home games at Harbour Stadium',
        'Bo Keeper played for them from 2001 to 2003',
    ],
    // Of eight clues: the honour is cut. The 2014 World Cup is the semi-final step, so the appearance names 2018.
    'nation-q770000001' => [
        'Cy Winger scored 3 goals for them',
        'Played at the 2018 FIFA World Cup',
        'Reached the semi-finals of the 2014 FIFA World Cup',
        'A member of UEFA',
        'Home of Beta United FC',
        'Bo Keeper won 80 caps for them',
        'Its FIFA code is TST',
    ],
    // Of nine clues: the confederation and the nation are cut.
    'stadium-q770000501' => [
        'Holds 45,362 spectators',
        'Opened in 1923',
        'Home of a club founded in 1899',
        'Home of a club founded in 1901',
        'Located in Portville',
        'Home of Alpha Town',
        'Home of Beta United FC',
    ],
    // Two entrants, two results, the type and the least and best known winner.
    'competition-q18756' => [
        'Golf Rangers played in it in 2012-13',
        'Hotel Albion played in it in 2012-13',
        'Beta United FC beat Alpha Town 2-1 in it in 2016-17',
        'Gamma City beat Alpha Town 2-1 in it in 2013-14',
        'Contested by clubs from across a continent',
        'Won by Alpha Town in 2012-13',
        'Won by Beta United FC in 2015-16',
    ],
];

/**
 * @param  list<array{string, int|null}>  $stadiums  the home stadium and the year it became one
 * @return array<string, mixed>
 */
function sbgClub(string $qid, string $name, int $sitelinks, ?string $nation = null, ?string $city = null, ?int $founded = null, array $stadiums = []): array
{
    return [
        'qid' => $qid, 'name' => $name, 'nation' => $nation, 'city' => $city, 'founded_year' => $founded,
        'stadiums' => array_map(fn (array $home): array => ['stadium' => $home[0], 'from_year' => $home[1], 'to_year' => null], $stadiums),
        'sitelinks' => $sitelinks,
    ];
}

/** @return array<string, mixed> */
function sbgSpell(string $team, string $start, string $end, ?int $apps = null, ?int $goals = null): array
{
    return ['team' => $team, 'start' => $start, 'end' => $end, 'loan' => false, 'league_apps' => $apps, 'league_goals' => $goals, 'ref' => '', 'retrieved' => '2026-12-01'];
}

/**
 * @param  list<array<string, mixed>>  $spells  of sbgSpell()
 * @return array<string, mixed>
 */
function sbgPerson(string $qid, string $name, int $sitelinks, string $born, string $position, array $spells): array
{
    foreach ($spells as $i => $spell) {
        $spells[$i]['ref'] = "$qid\$spell-".($i + 1);
    }

    return ['qid' => $qid, 'name' => $name, 'born' => $born, 'nation' => null, 'position' => $position, 'spells' => $spells, 'sitelinks' => $sitelinks];
}

/**
 * @param  list<string>  $others  the teams of the edition besides the winner
 * @return array<string, mixed>
 */
function sbgEdition(string $qid, string $competition, string $season, int $sitelinks, ?string $winner, array $others = []): array
{
    $teams = $winner === null ? $others : [$winner, ...$others];
    sort($teams);

    return [
        'qid' => $qid, 'competition' => $competition, 'season' => $season, 'start' => null, 'end' => null,
        'winner' => $winner === null ? null : ['team' => $winner, 'ref' => "{$qid}\$winner"],
        'teams' => array_map(fn (string $team): array => ['team' => $team, 'ref' => "{$qid}\$team-{$team}"], $teams),
        'ref' => "{$qid}\$edition", 'retrieved' => '2026-12-01', 'sitelinks' => $sitelinks,
    ];
}

/** @return array<string, mixed> */
function sbgMatch(string $competition, string $season, string $date, string $home, string $away, int $line): array
{
    return ['competition' => $competition, 'season' => $season, 'round' => 'Group A', 'date' => $date, 'home' => $home, 'away' => $away,
        'score' => [2, 1], 'ht' => null, 'et' => null, 'pens' => null, 'ref' => SBG_OPENFOOTBALL.":$season/cup.txt#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * The same match in martj42.
 *
 * @param  array<string, mixed>  $match  of sbgMatch()
 * @return array<string, mixed>
 */
function sbgMartjMatch(array $match, int $line): array
{
    return ['date' => $match['date'], 'home' => $match['home'], 'away' => $match['away'], 'score' => $match['score'], 'tournament' => 'FIFA World Cup',
        'city' => null, 'country' => null, 'neutral' => true, 'ref' => SBG_MARTJ42.":results.csv#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * A goal of the fixture player.
 *
 * @param  array<string, mixed>  $match  of sbgMatch()
 * @return array<string, mixed>
 */
function sbgGoal(array $match, string $team, int $minute, int $line, string $retrieved = '2026-12-01'): array
{
    return ['match' => $match['ref'], 'team' => $team, 'scorer' => SBG_PLAYER, 'scorer_name' => 'Ada Striker', 'minute' => $minute, 'stoppage' => null,
        'penalty' => false, 'own_goal' => false, 'ref' => SBG_OPENFOOTBALL.":{$match['season']}/cup.txt#L$line", 'retrieved' => $retrieved];
}

/**
 * A goal of the fixture player in martj42.
 *
 * @param  array<string, mixed>  $match  of sbgMartjMatch()
 * @return array<string, mixed>
 */
function sbgMartjGoal(array $match, string $team, int $minute, int $line): array
{
    return ['match' => $match['ref'], 'team' => $team, 'scorer' => SBG_PLAYER, 'scorer_name' => 'Ada Striker', 'minute' => $minute,
        'penalty' => false, 'own_goal' => false, 'ref' => SBG_MARTJ42.":goalscorers.csv#L$line", 'retrieved' => '2026-12-01'];
}

/**
 * A snapshot directory with the fixture catalogue. The player's goal of 2016-17 is in openfootball only (single), the
 * one of 2018 in both sources (confirmed), and the sources disagree on the minute of the one of 2014 (conflicting),
 * at the edition with the fewest sitelinks. Every row was retrieved on 2026-12-01 unless $leagueRetrieved says other
 * for the 2016-17 goal.
 */
function sbgSnapshot(string $born = '1987-06-24', string $leagueRetrieved = '2026-12-01'): string
{
    $league = sbgMatch('champions_league', '2016-17', '2016-09-14', SBG_BETA, SBG_ALPHA, 100);
    $league2013 = sbgMatch('champions_league', '2013-14', '2013-09-18', SBG_GAMMA, SBG_ALPHA, 110);
    $cup2014 = sbgMatch('world_cup', '2014', '2014-06-15', SBG_TESTLAND_TEAM, SBG_OTHERLAND_TEAM, 200);
    $cup2018 = sbgMatch('world_cup', '2018', '2018-06-15', SBG_TESTLAND_TEAM, SBG_OTHERLAND_TEAM, 300);
    $martj2014 = sbgMartjMatch($cup2014, 9000);
    $martj2018 = sbgMartjMatch($cup2018, 9100);

    $lines = [
        'nations' => [
            ['qid' => SBG_TESTLAND, 'name' => 'Testland', 'fifa_code' => 'TST', 'confederation' => 'UEFA', 'sitelinks' => 150],
            ['qid' => 'Q770000002', 'name' => 'Otherland', 'fifa_code' => null, 'confederation' => 'UEFA', 'sitelinks' => 120],
        ],
        'stadiums' => [
            ['qid' => SBG_STADIUM, 'name' => 'Harbour Stadium', 'nation' => SBG_TESTLAND, 'city' => 'Portville', 'capacity' => 45362, 'opened_year' => 1923, 'sitelinks' => 40],
        ],
        'clubs' => [
            sbgClub(SBG_ALPHA, 'Alpha Town', 20, founded: 1899, stadiums: [[SBG_STADIUM, 1899]]),
            sbgClub(SBG_BETA, 'Beta United FC', 90, SBG_TESTLAND, 'Portville', 1901, [[SBG_STADIUM, 1923]]),
            sbgClub(SBG_GAMMA, 'Gamma City', 30),
            sbgClub(SBG_DELTA, 'Delta Rovers', 40),
            sbgClub(SBG_ECHO, 'Echo Wanderers', 31),
            sbgClub(SBG_FOXTROT, 'Foxtrot Athletic', 35),
            // Two clubs that only entered the Champions League: its entrant clues. Too little known for a puzzle.
            sbgClub(SBG_GOLF, 'Golf Rangers', 25),
            sbgClub(SBG_HOTEL, 'Hotel Albion', 26),
        ],
        'national_teams' => [
            ['qid' => SBG_TESTLAND_TEAM, 'name' => "Testland men's national football team", 'nation' => SBG_TESTLAND, 'gender' => 'men', 'sitelinks' => 70],
            ['qid' => SBG_OTHERLAND_TEAM, 'name' => "Otherland men's national football team", 'nation' => 'Q770000002', 'gender' => 'men', 'sitelinks' => 20],
        ],
        'competitions' => [
            ['qid' => 'Q18756', 'name' => 'UEFA Champions League', 'type' => 'continental', 'nation' => null, 'sitelinks' => 90],
            ['qid' => 'Q19317', 'name' => 'FIFA World Cup', 'type' => 'international', 'nation' => null, 'sitelinks' => 200],
        ],
        'editions' => [
            sbgEdition('Q770000401', 'Q18756', '2012-13', 11, SBG_ALPHA, [SBG_GOLF, SBG_HOTEL]),
            sbgEdition('Q770000402', 'Q18756', '2013-14', 12, SBG_GAMMA),
            sbgEdition('Q770000403', 'Q18756', '2014-15', 13, SBG_DELTA),
            sbgEdition('Q770000404', 'Q18756', '2015-16', 15, SBG_BETA),
            sbgEdition('Q770000405', 'Q18756', '2016-17', 25, SBG_ECHO),
            sbgEdition('Q770000406', 'Q18756', '2017-18', 70, SBG_BETA),
            sbgEdition('Q770000407', 'Q18756', '2018-19', 16, SBG_FOXTROT),
            sbgEdition('Q770000408', 'Q19317', '2010', 30, SBG_TESTLAND_TEAM),
            sbgEdition('Q770000409', 'Q19317', '2014', 10, null, [SBG_TESTLAND_TEAM, SBG_OTHERLAND_TEAM]),
            sbgEdition('Q770000410', 'Q19317', '2018', 40, null, [SBG_TESTLAND_TEAM, SBG_OTHERLAND_TEAM]),
            sbgEdition('Q770000411', 'Q19317', '2026', 5, null, [SBG_TESTLAND_TEAM]),
        ],
        'people' => [
            sbgPerson(SBG_PLAYER, 'Ada Striker', 60, $born, 'forward', [
                sbgSpell(SBG_ALPHA, '2004', '2006', 30, 8),
                sbgSpell(SBG_BETA, '2006', '2012'),
                sbgSpell(SBG_GAMMA, '2012', '2012'),
            ]),
            sbgPerson('Q770000101', 'Bo Keeper', 65, '1980-01-02', 'goalkeeper', [
                sbgSpell(SBG_BETA, '2001', '2003'),
                sbgSpell(SBG_TESTLAND_TEAM, '2000', '2010', 80),
            ]),
            sbgPerson('Q770000102', 'Cy Winger', 55, '1985-03-04', 'midfielder', [
                sbgSpell(SBG_TESTLAND_TEAM, '2008', '2011', 12, 3),
            ]),
        ],
        'openfootball/matches' => [$league2013, $league, $cup2014, $cup2018],
        'openfootball/goals' => [
            sbgGoal($league, SBG_BETA, 10, 101, $leagueRetrieved),
            sbgGoal($cup2014, SBG_TESTLAND_TEAM, 12, 201),
            sbgGoal($cup2018, SBG_TESTLAND_TEAM, 40, 301),
        ],
        'martj42/matches' => [$martj2014, $martj2018],
        'martj42/goals' => [
            sbgMartjGoal($martj2014, SBG_TESTLAND_TEAM, 80, 9001),
            sbgMartjGoal($martj2018, SBG_TESTLAND_TEAM, 40, 9101),
        ],
    ];

    return CatalogueFixture::make(array_map(fn (array $rows): Closure => fn (): array => $rows, $lines), from: '../empty');
}

/** Points config content.catalogue_path at a new fixture snapshot and syncs it, as db:seed would. */
function sbgSync(string $born = '1987-06-24', string $leagueRetrieved = '2026-12-01'): string
{
    $dir = sbgSnapshot($born, $leagueRetrieved);
    config(['content.catalogue_path' => $dir]);
    $code = Artisan::call('catalogue:sync');
    expect($code)->toBe(0, Artisan::output());

    // The sync never writes a stage: Testland reached the semi-finals of the 2014 World Cup.
    $teams = Entity::query()->whereIn('wikidata_qid', [SBG_TESTLAND_TEAM, 'Q770000409'])->pluck('id', 'wikidata_qid');
    EditionTeam::query()->where('team_id', $teams[SBG_TESTLAND_TEAM])->where('edition_id', $teams['Q770000409'])->update(['stage' => Stage::SemiFinal]);

    return $dir;
}

/** An empty directory for the generated file. */
function sbgOut(): string
{
    $dir = sys_get_temp_dir().'/footy-sbs-gen-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($dir);

    return $dir;
}

/** @return array{int, string} the exit code and the output of the command writing into $out */
function sbgRun(string $out): array
{
    $code = Artisan::call('content:generate-step-by-step', ['--path' => $out]);

    return [$code, Artisan::output()];
}

/** @return array<string, array<string, mixed>> the items of a successful run, by key, in the order of the file */
function sbgGenerate(?string $out = null): array
{
    $out ??= sbgOut();
    [$code, $output] = sbgRun($out);
    expect($code)->toBe(0, $output);
    $items = json_decode((string) file_get_contents($out.'/'.StepByStepFile::FILE), true, flags: JSON_THROW_ON_ERROR);

    return array_column($items, null, 'key');
}

/**
 * @param  array<string, array<string, mixed>>  $items
 * @return array<string, list<string>> the step texts by key
 */
function sbgTexts(array $items): array
{
    return array_map(fn (array $item): array => array_column($item['steps'], 'text'), $items);
}

/**
 * The spellings a round takes for an item: the stored aliases of its answer and its extra aliases, as norm() gives
 * them.
 *
 * @param  array<string, mixed>  $item
 * @return list<string>
 */
function sbgAccepted(array $item): array
{
    $entity = Entity::query()->where('wikidata_qid', $item['answer'])->with('aliases')->firstOrFail();

    return array_values(array_unique([
        ...$entity->aliases->pluck('alias_norm')->all(),
        ...array_map(TextNormalizer::norm(...), $item['extra_aliases']),
    ]));
}

it('writes one puzzle of every kind and says what it wrote and skipped', function () {
    sbgSync();
    $out = sbgOut();

    [$code, $output] = sbgRun($out);

    expect($code)->toBe(0, $output)
        ->and(explode("\n", mb_rtrim($output)))->toBe([
            "Wrote 5 puzzles to $out/step-by-step-generated.json: player 1, club 1, nation 1, stadium 1, competition 1.",
            // Bo Keeper (4 clues) and the World Cup (5) have under seven clues. Cy Winger (12 caps, no club of a big
            // competition) is no answer at all, so he is not counted.
            'Skipped: generic_word 0, given_name 0, hand_written 0, long_name 0, same_first_step 0, too_few_clues 2',
        ]);

    $file = StepByStepFile::load($out);

    expect($file->errors())->toBe([])
        ->and($file->checkDatabase())->toBe([])
        ->and(array_column($file->items(), 'key'))->toBe(SBG_KEYS)
        ->and((string) file_get_contents($out.'/'.StepByStepFile::FILE))->toBe(StepByStepFile::encode($file->items()));
});

it('writes into config content.generated_path without --path, creating the directory', function () {
    sbgSync();
    $out = sbgOut().'/new';
    config(['content.generated_path' => $out]);

    $code = Artisan::call('content:generate-step-by-step');

    expect($code)->toBe(0, Artisan::output())
        ->and(array_column(StepByStepFile::load($out)->items(), 'key'))->toBe(SBG_KEYS);
});

it('writes the same bytes on a second run and sends no request', function () {
    Http::fake();
    sbgSync();
    $first = sbgOut();
    $second = sbgOut();

    sbgGenerate($first);
    $bytes = (string) file_get_contents($first.'/'.StepByStepFile::FILE);
    sbgGenerate($first);
    sbgGenerate($second);

    expect((string) file_get_contents($first.'/'.StepByStepFile::FILE))->toBe($bytes)
        ->and((string) file_get_contents($second.'/'.StepByStepFile::FILE))->toBe($bytes);
    Http::assertNothingSent();
});

it('gives the seven steps of every kind in ladder order', function () {
    sbgSync();

    $items = sbgGenerate();

    expect(sbgTexts($items))->toBe(SBG_STEPS);

    $player = $items['player-q770000100'];
    unset($player['steps']);

    expect($player)->toBe([
        'key' => 'player-q770000100',
        'kind' => 'player',
        'answer' => SBG_PLAYER,
        'name' => 'Ada Striker',
        'extra_aliases' => ['Striker'],
        'difficulty' => 3,
        'tags' => ['Q18756', 'Q19317', SBG_PLAYER, SBG_ALPHA, SBG_BETA],
    ]);
});

it('gives every step its type, rank and fact, in rank order, within the limit per type', function () {
    sbgSync();

    foreach (sbgGenerate() as $item) {
        $steps = $item['steps'];
        $facts = array_column($steps, 'fact');
        $ranks = array_column($steps, 'rank');
        $sorted = $ranks;
        sort($sorted);

        foreach ($steps as $step) {
            expect(array_keys($step))->toBe(['type', 'rank', 'fact', 'text', 'sources'])
                ->and($step['type'])->toBeString()->not->toBe('')
                ->and($step['fact'])->toBeString()->not->toBe('')
                ->and($step['rank'])->toBeInt()->toBeGreaterThanOrEqual(1);
        }

        expect($facts)->toBe(array_values(array_unique($facts)), $item['key'])
            ->and($ranks)->toBe($sorted, $item['key'])
            ->and(max(array_count_values(array_column($steps, 'type'))))->toBeLessThanOrEqual(2, $item['key']);
    }
});

it('uses single and confirmed facts and no conflicting one', function () {
    sbgSync();

    $confirmations = Goal::query()->with('match.edition')->get()
        ->mapWithKeys(fn (Goal $goal): array => [(string) $goal->match?->edition?->season => $goal->confirmation])->all();
    ksort($confirmations);

    expect($confirmations)->toBe(['2014' => Confirmation::Conflicting, '2016-17' => Confirmation::Single, '2018' => Confirmation::Confirmed]);

    $texts = sbgTexts(sbgGenerate())['player-q770000100'];

    expect($texts)->toContain('Scored 1 goal at the 2016-17 UEFA Champions League', 'Scored 1 goal at the 2018 FIFA World Cup')
        // The least known of the three editions, so it would come first among the goals if it counted.
        ->not->toContain('Scored 1 goal at the 2014 FIFA World Cup');
});

it('takes the as-of year from the newest retrieval date of the facts', function () {
    sbgSync();

    expect(sbgTexts(sbgGenerate())['nation-q770000001'])->not->toContain('Played at the 2026 FIFA World Cup');

    // One goal retrieved in 2027: the editions of 2026 are over.
    sbgSync(leagueRetrieved: '2027-01-05');

    expect(sbgTexts(sbgGenerate())['nation-q770000001'][1])->toBe('Played at the 2026 FIFA World Cup');
});

it('changes only the puzzles built on a changed fact, and no key', function () {
    sbgSync();
    $before = sbgGenerate();

    sbgSync(born: '1986-06-24');
    $after = sbgGenerate();

    expect(array_keys($after))->toBe(array_keys($before));

    $changed = array_values(array_filter(array_keys($before), fn (string $key): bool => $after[$key] !== $before[$key]));

    expect($changed)->toBe(['player-q770000100'])
        ->and(sbgTexts($after)['player-q770000100'][0])->toBe('Born in 1986');

    $expected = $before['player-q770000100'];
    $expected['steps'][0]['text'] = 'Born in 1986';

    expect($after['player-q770000100'])->toBe($expected);
});

it('gives every puzzle seven different clues, each with a catalogue source and no word of the answer', function () {
    sbgSync();

    foreach (sbgGenerate() as $item) {
        $texts = array_column($item['steps'], 'text');
        $entity = Entity::query()->where('wikidata_qid', $item['answer'])->with('aliases')->firstOrFail();
        $answerWords = StepAliases::answerWords([$item['name'], ...$entity->aliases->pluck('alias')->all(), ...$item['extra_aliases']]);

        expect($texts)->toHaveCount(7)
            ->and(array_unique(array_map(TextNormalizer::norm(...), $texts)))->toHaveCount(7);

        foreach ($item['steps'] as $step) {
            expect(mb_trim($step['text']))->not->toBe('')
                ->and(array_intersect(NameForms::tokens($step['text']), $answerWords))->toBe([], $step['text'])
                ->and($step['sources'])->not->toBe([]);

            foreach ($step['sources'] as $source) {
                expect($source['url'])->toMatch('~^https://(www\.wikidata\.org/wiki/Q\d+$|github\.com/(openfootball|martj42)/)~')
                    ->and($source['note'])->toMatch('~^(Wikidata|openfootball|martj42/international_results) ~');
            }
        }
    }
});

it('accepts a family name and a short form, and no first name or generic word alone', function () {
    sbgSync();
    $items = sbgGenerate();
    $matcher = new AnswerMatcher;
    $takes = fn (string $key, string $guess): bool => $matcher->isName(TextNormalizer::norm($guess), sbgAccepted($items[$key]));

    expect($takes('player-q770000100', 'Striker'))->toBeTrue()
        ->and($takes('player-q770000100', 'Ada Striker'))->toBeTrue()
        ->and($takes('player-q770000100', 'Ada'))->toBeFalse()
        ->and($takes('club-q770000202', 'Beta United'))->toBeTrue()
        ->and($takes('club-q770000202', 'FC'))->toBeFalse()
        ->and($takes('stadium-q770000501', 'Harbour'))->toBeTrue()
        ->and($takes('stadium-q770000501', 'Stadium'))->toBeFalse();
});

it('skips the answer of a hand-written puzzle and a puzzle that opens with its first step', function () {
    $pack = ContentPackFixture::make([
        'entities' => fn (array $entities): array => [...$entities, ['qid' => SBG_BETA, 'kind' => 'club', 'name' => 'Beta United FC', 'aliases' => []]],
        'step_by_step' => function (array $puzzles): array {
            $hand = [...$puzzles[0], 'key' => 'hand-beta', 'answer' => SBG_BETA, 'tags' => [SBG_BETA]];
            // The first step of the generated stadium puzzle, in other letters.
            $hand['steps'][0]['text'] = 'HOLDS 45,362 spectators!';

            return [...$puzzles, $hand];
        },
    ]);
    config(['content.path' => $pack]);
    sbgSync();
    $out = sbgOut();

    [$code, $output] = sbgRun($out);

    expect($code)->toBe(0, $output)
        ->and(explode("\n", mb_rtrim($output)))->toBe([
            "Wrote 3 puzzles to $out/step-by-step-generated.json: player 1, club 0, nation 1, stadium 0, competition 1.",
            'Skipped: generic_word 0, given_name 0, hand_written 1, long_name 0, same_first_step 1, too_few_clues 2',
        ]);
});

it('writes a file the seeder syncs as generated puzzles', function () {
    sbgSync();
    $out = sbgOut();
    sbgGenerate($out);
    config(['content.generated_path' => $out]);

    $code = Artisan::call('db:seed', ['--class' => StepByStepGeneratedSeeder::class, '--force' => true]);
    // output() empties the buffer, so it is read once.
    $output = Artisan::output();

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('step_by_step_generated: 5 created')
        ->and(Puzzle::query()->where('game', Game::StepByStep)->where('source', PuzzleSource::Generated)->orderBy('id')->pluck('label')->all())
        ->toBe(SBG_KEYS);
});

it('refuses a catalogue the database was never synced with and writes nothing', function () {
    $catalogue = sbgSnapshot();
    config(['content.catalogue_path' => $catalogue]);
    $out = sbgOut();

    [$code, $output] = sbgRun($out);

    expect($code)->toBe(1)
        ->and(mb_rtrim($output))->toBe("The catalogue in $catalogue is not the one the database was last synced with: run content:sync and catalogue:sync first.")
        ->and(File::allFiles($out))->toBe([]);
});

it('refuses a catalogue that changed since the last sync', function () {
    sbgSync();
    $changed = sbgSnapshot(born: '1986-06-24');
    config(['content.catalogue_path' => $changed]);
    $out = sbgOut();

    [$code, $output] = sbgRun($out);

    expect($code)->toBe(1)
        ->and($output)->toContain("The catalogue in $changed is not the one the database was last synced with")
        ->and(File::allFiles($out))->toBe([]);
});

it('refuses a content pack with errors and writes nothing', function () {
    $pack = ContentPackFixture::make();
    config(['content.path' => $pack]);
    sbgSync();
    $puzzles = json_decode((string) file_get_contents("$pack/step_by_step.json"), true, flags: JSON_THROW_ON_ERROR);
    unset($puzzles[0]['difficulty']);
    // The pack's entities.json, which the catalogue fingerprint covers, stays as it was.
    file_put_contents("$pack/step_by_step.json", json_encode($puzzles, JSON_THROW_ON_ERROR));
    $out = sbgOut();

    [$code, $output] = sbgRun($out);

    expect($code)->toBe(1)
        ->and($output)->toContain("The content pack in $pack has 1 error(s); nothing was written:")
        ->and($output)->toContain('step_by_step.json: "fixture-club" needs a difficulty')
        ->and(File::allFiles($out))->toBe([]);
});
