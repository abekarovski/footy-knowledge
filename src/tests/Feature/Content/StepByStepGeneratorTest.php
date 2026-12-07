<?php

use App\Catalogue\Identity\NameForms;
use App\Content\Generation\FirstClueCounter;
use App\Content\Generation\StepAliases;
use App\Content\Generation\StepAudit;
use App\Content\Generation\StepByStepFile;
use App\Content\Generation\StepByStepGenerator;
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

// content:generate-step-by-step, from a fixture snapshot written here and synced with catalogue:sync: the player Ada
// Striker, the club Beta United FC, the nation Testland, Harbour Stadium and the Champions League. The clues of each
// kind are the builders' own (their texts are tested in <Kind>CluesTest), so these tests check what the command makes of
// them: the pipeline, the first clue counted against the synced tables, the rules of one puzzle and the file. The
// hand-written puzzles come from the fixture content pack.

beforeEach(function () {
    config([
        'content.path' => ContentPackFixture::DIR.'/valid',
        // The thresholds and tiers of this file, whatever the live ones are.
        'content.step_by_step' => [
            'min_sitelinks' => ['player' => 50, 'club' => 50, 'nation' => 60, 'stadium' => 30, 'competition' => 80],
            'tiers' => ['player' => [100, 70], 'club' => [100, 70], 'nation' => [90, 75], 'stadium' => [60, 45], 'competition' => [100, 80]],
            'max_per_type' => 1,
            'first_clue_max_candidates' => 5,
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

/** The reasons a candidate gets no puzzle, in the order the command prints them. */
const SBG_REASONS = ['generic_word', 'given_name', 'hand_written', 'long_name', 'no_first_clue', 'repeated_facts', 'same_first_step', 'too_few_clues'];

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
            sbgEdition('Q770000403', 'Q18756', '2014-15', 13, SBG_DELTA, [SBG_BETA]),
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

    // The sync never writes a stage: Testland reached the semi-finals of the 2014 World Cup, Beta United the final of
    // the 2014-15 Champions League.
    $teams = Entity::query()->whereIn('wikidata_qid', [SBG_TESTLAND_TEAM, SBG_BETA, 'Q770000409', 'Q770000403'])->pluck('id', 'wikidata_qid');
    EditionTeam::query()->where('team_id', $teams[SBG_TESTLAND_TEAM])->where('edition_id', $teams['Q770000409'])->update(['stage' => Stage::SemiFinal]);
    EditionTeam::query()->where('team_id', $teams[SBG_BETA])->where('edition_id', $teams['Q770000403'])->update(['stage' => Stage::Final]);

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

/**
 * The seven steps of every item: ranks that never descend, one source, no fact, key or type twice (the cap of the
 * config), and a first step that is no bare type.
 *
 * @param  array<string, array<string, mixed>>  $items
 */
function sbgAssertRules(array $items): void
{
    foreach ($items as $key => $item) {
        $steps = $item['steps'];
        $ranks = array_column($steps, 'rank');
        $sorted = $ranks;
        sort($sorted);
        $facts = array_column($steps, 'fact');
        $keys = array_merge(...array_column($steps, 'keys'));
        $types = array_column($steps, 'type');

        expect($steps)->toHaveCount(7)
            ->and($ranks)->toBe($sorted, $key)
            ->and($facts)->toBe(array_values(array_unique($facts)), $key)
            ->and($keys)->toBe(array_values(array_unique($keys)), $key)
            ->and(max(array_count_values($types)))->toBeLessThanOrEqual(1, $key)
            ->and($types[0])->not->toBeIn(['born', 'position', 'capacity', 'caps'], $key);

        foreach ($steps as $step) {
            expect(array_keys($step))->toBe(['type', 'rank', 'fact', 'keys', 'text', 'sources'])
                ->and($step['type'])->toBeString()->not->toBe('')
                ->and($step['fact'])->toBeString()->not->toBe('')
                ->and($step['rank'])->toBeInt()->toBeGreaterThanOrEqual(1)
                ->and($step['sources'])->toHaveCount(1);
        }
    }
}

it('writes the puzzles of the fixture and says what it wrote and skipped', function () {
    sbgSync();
    $out = sbgOut();

    [$code, $output] = sbgRun($out);

    $file = StepByStepFile::load($out);
    $kinds = array_count_values(array_column($file->items(), 'kind'));
    $lines = explode("\n", mb_rtrim($output));

    expect($code)->toBe(0, $output)
        ->and($lines)->toHaveCount(2)
        ->and($lines[0])->toBe('Wrote '.count($file->items())." puzzles to $out/step-by-step-generated.json: player ".($kinds['player'] ?? 0).', club '.($kinds['club'] ?? 0).', nation '.($kinds['nation'] ?? 0).', stadium '.($kinds['stadium'] ?? 0).', competition '.($kinds['competition'] ?? 0).'.')
        // Every reason, also the two of the first clue rule, in the order of the reasons.
        ->and($lines[1])->toMatch('/^Skipped: '.implode(', ', array_map(fn (string $reason): string => "$reason \\d+", SBG_REASONS)).'$/')
        ->and($file->items())->not->toBe([])
        ->and($file->errors())->toBe([])
        ->and($file->checkDatabase())->toBe([])
        ->and((string) file_get_contents($out.'/'.StepByStepFile::FILE))->toBe(StepByStepFile::encode($file->items()));
});

it('writes into config content.generated_path without --path, creating the directory', function () {
    sbgSync();
    $out = sbgOut().'/new';
    config(['content.generated_path' => $out]);

    $code = Artisan::call('content:generate-step-by-step');
    $file = StepByStepFile::load($out);

    expect($code)->toBe(0, Artisan::output())
        ->and($file->errors())->toBe([])
        ->and($file->items())->not->toBe([]);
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

it('gives every puzzle seven steps in ladder order that follow the rules against repeated facts', function () {
    sbgSync();

    $items = sbgGenerate();

    expect($items)->not->toBe([]);
    sbgAssertRules($items);
});

it('opens every puzzle with a first clue counted against the synced tables', function () {
    sbgSync();
    $counter = new FirstClueCounter;

    $items = sbgGenerate();

    expect($items)->not->toBe([]);

    foreach ($items as $key => $item) {
        $first = $item['first'];

        expect(array_keys($first))->toBe(['match', 'candidates'], $key)
            ->and($first['match']['rule'])->toBeString()
            ->and($first['candidates'])->toBeInt()->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(5)
            // The count of the file is the count of the tables, by the predicate of the first clue.
            ->and($counter->count($item['kind'], $first['match']))->toBe($first['candidates'], $key);
    }
});

it('uses single and confirmed facts and no conflicting one', function () {
    sbgSync();

    $confirmations = Goal::query()->with('match.edition')->get()
        ->mapWithKeys(fn (Goal $goal): array => [(string) $goal->match?->edition?->season => $goal->confirmation])->all();
    ksort($confirmations);

    expect($confirmations)->toBe(['2014' => Confirmation::Conflicting, '2016-17' => Confirmation::Single, '2018' => Confirmation::Confirmed]);

    $items = sbgGenerate();

    // The source reference of no step is that of a row the sources disagree on.
    expect($items)->not->toBe([])
        ->and(StepAudit::conflicting(array_values($items)))->toBe([]);
});

it('takes the as-of year from the newest retrieval date of the facts', function () {
    $asOfYear = fn (): ?int => (new ReflectionMethod(StepByStepGenerator::class, 'asOfYear'))->invoke(app(StepByStepGenerator::class));

    expect($asOfYear())->toBeNull();

    sbgSync();

    expect($asOfYear())->toBe(2026);

    // One goal retrieved in 2027: the editions of 2026 are over.
    sbgSync(leagueRetrieved: '2027-01-05');

    expect($asOfYear())->toBe(2027);
});

it('changes only the puzzles built on a changed fact, and no key', function () {
    sbgSync();
    $before = sbgGenerate();

    sbgSync(born: '1986-06-24');
    $after = sbgGenerate();

    expect(array_keys($after))->toBe(array_keys($before));

    $changed = array_values(array_filter(array_keys($before), fn (string $key): bool => $after[$key] !== $before[$key]));

    // Only the player's puzzle can hold his year of birth.
    expect(array_diff($changed, ['player-q770000100']))->toBe([]);
});

it('gives every puzzle seven different clues, each with a catalogue source and no word of the answer', function () {
    sbgSync();
    $items = sbgGenerate();

    expect($items)->not->toBe([]);

    foreach ($items as $item) {
        $texts = array_column($item['steps'], 'text');
        $entity = Entity::query()->where('wikidata_qid', $item['answer'])->with('aliases')->firstOrFail();
        $answerWords = StepAliases::answerWords([$item['name'], ...$entity->aliases->pluck('alias')->all(), ...$item['extra_aliases']]);

        expect($texts)->toHaveCount(7)
            ->and(array_unique(array_map(TextNormalizer::norm(...), $texts)))->toHaveCount(7);

        foreach ($item['steps'] as $step) {
            expect(mb_trim($step['text']))->not->toBe('')
                ->and(array_intersect(NameForms::tokens($step['text']), $answerWords))->toBe([], $step['text'])
                ->and($step['sources'])->toHaveCount(1);

            foreach ($step['sources'] as $source) {
                expect($source['url'])->toMatch('~^https://(www\.wikidata\.org/wiki/Q\d+$|github\.com/(openfootball|martj42)/)~')
                    ->and($source['note'])->toMatch('~^(Wikidata|openfootball|martj42/international_results) ~');
            }
        }
    }
});

it('accepts the name of every answer and neither FC nor Stadium alone', function () {
    sbgSync();
    $items = sbgGenerate();
    $matcher = new AnswerMatcher;

    expect($items)->not->toBe([]);

    foreach ($items as $key => $item) {
        $accepted = sbgAccepted($item);

        expect($matcher->isName(TextNormalizer::norm($item['name']), $accepted))->toBeTrue($key)
            ->and($matcher->isName('fc', $accepted))->toBeFalse($key)
            ->and($matcher->isName('stadium', $accepted))->toBeFalse($key);
    }
});

it('skips the answer of a hand-written puzzle', function () {
    sbgSync();
    $first = array_values(sbgGenerate())[0];
    $kinds = ['player' => 'person', 'club' => 'club', 'nation' => 'nation', 'stadium' => 'stadium', 'competition' => 'competition'];
    $pack = ContentPackFixture::make([
        'entities' => fn (array $entities): array => [...$entities, ['qid' => $first['answer'], 'kind' => $kinds[$first['kind']], 'name' => $first['name'], 'aliases' => []]],
        'step_by_step' => function (array $puzzles) use ($first): array {
            $hand = [...$puzzles[0], 'key' => 'hand-'.$first['key'], 'answer' => $first['answer'], 'tags' => [$first['answer']]];

            return [...$puzzles, $hand];
        },
    ]);
    config(['content.path' => $pack]);
    // The pack's entities are part of the catalogue fingerprint: sync again.
    sbgSync();
    $out = sbgOut();

    [$code, $output] = sbgRun($out);

    expect($code)->toBe(0, $output)
        ->and(array_column(StepByStepFile::load($out)->items(), 'key'))->not->toContain($first['key'])
        ->and($output)->toContain('hand_written 1');
});

it('writes a file the seeder syncs as generated puzzles', function () {
    sbgSync();
    $out = sbgOut();
    $keys = array_keys(sbgGenerate($out));
    config(['content.generated_path' => $out]);

    $code = Artisan::call('db:seed', ['--class' => StepByStepGeneratedSeeder::class, '--force' => true]);
    // output() empties the buffer, so it is read once.
    $output = Artisan::output();

    expect($keys)->not->toBe([])
        ->and($code)->toBe(0, $output)
        ->and($output)->toContain('step_by_step_generated: '.count($keys).' created')
        ->and(Puzzle::query()->where('game', Game::StepByStep)->where('source', PuzzleSource::Generated)->orderBy('id')->pluck('label')->all())
        ->toBe($keys)
        // Neither the keys nor the first clue reach a puzzle.
        ->and(Puzzle::query()->where('source', PuzzleSource::Generated)->get()->every(fn (Puzzle $puzzle): bool => array_keys($puzzle->content) === ['steps']))->toBeTrue();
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
