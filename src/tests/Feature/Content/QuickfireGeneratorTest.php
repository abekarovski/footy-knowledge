<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\JsonLines;
use App\Console\Commands\CatalogueFetch;
use App\Content\Generation\QuickfireGenerator;
use App\Content\Generation\SourceRefs;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Fixtures\CatalogueFixture;

/*
 * content:generate-quickfire on the fixture snapshot tests/Fixtures/catalogue/snapshot/quickfire, a copy of `valid`
 * plus: the 2022 World Cup with Wikidata and openfootball naming the same six teams, a confirmed group match with
 * complete goals and squads (Argentina v England; England's goals include an own goal only openfootball gives and one
 * only martj42 gives), a confirmed quarter-final shootout (Croatia beat France), a match only openfootball has
 * (Germany v Brazil), one whose score differs (England v Brazil), two Euro 2016 group matches, the Wikidata teams of
 * Euro 2012 and World Cup 2018, a complete 4-team La Liga 2016-17 and a 2017-18 whose Wikidata winner differs, and
 * sitelinks.jsonl. The final of 2022 (3-3 after extra time, 2-2 after 90 minutes, penalties) is from `valid`.
 */

const QG_WCJ = 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json';

const QG_MJ = 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd';

const QG_LL = 'openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361';

const QG_KEYS = ['key', 'context', 'question', 'options', 'answer', 'facts_as_of', 'difficulty', 'tags', 'sources'];

beforeEach(function () {
    $this->qgPack = storage_path('framework/testing/quickfire-pack-'.Str::random(10));
    File::ensureDirectoryExists($this->qgPack);
    qgPack();
    config(['content.path' => $this->qgPack]);
    $this->qgMemory = ini_get('memory_limit');
});

afterEach(function () {
    ini_set('memory_limit', (string) $this->qgMemory);
    File::deleteDirectory($this->qgPack);
    CatalogueFixture::cleanup();
});

/**
 * Writes the test pack: the two international competitions (their pack names) and the hand-written questions.
 *
 * @param  list<array<string, mixed>>  $handWritten
 * @param  list<array<string, mixed>>  $entities
 */
function qgPack(array $handWritten = [], array $entities = []): void
{
    $entities = [
        ['qid' => 'Q19317', 'kind' => 'competition', 'name' => 'FIFA World Cup', 'type' => 'international'],
        ['qid' => 'Q260858', 'kind' => 'competition', 'name' => 'UEFA European Championship', 'type' => 'international'],
        ...$entities,
    ];
    File::put(test()->qgPack.'/entities.json', json_encode($entities, JSON_THROW_ON_ERROR));
    File::put(test()->qgPack.'/quickfire.json', json_encode($handWritten, JSON_THROW_ON_ERROR));
}

/**
 * @param  array<string, (callable(list<array<string, mixed>>): list<mixed>)|null>  $changes
 * @return array{items: array<string, array<string, mixed>>, counts: array<string, int>} the items by key
 */
function qgGenerate(array $changes = []): array
{
    $result = app(QuickfireGenerator::class)->generate(CatalogueFixture::make($changes, from: 'quickfire'), test()->qgPack);

    return ['items' => array_column($result['items'], null, 'key'), 'counts' => $result['counts']];
}

/**
 * A change of every line $when accepts.
 *
 * @return Closure(list<array<string, mixed>>): list<array<string, mixed>>
 */
function qgWhere(Closure $when, Closure $change): Closure
{
    return fn (array $lines): array => array_map(fn (array $line) => $when($line) ? $change($line) : $line, $lines);
}

/**
 * @param  list<string>  $refs
 * @return list<array{url: string, note: string}>
 */
function qgSources(array $refs): array
{
    return array_map(fn (string $ref) => ['url' => SourceRefs::url($ref), 'note' => $ref], $refs);
}

/** @return array<string, mixed> */
function qgItem(string $key, string $question, array $options, string $answer, int $difficulty, array $tags, array $refs): array
{
    return [
        'key' => $key, 'context' => null, 'question' => $question, 'options' => $options, 'answer' => $answer,
        'facts_as_of' => null, 'difficulty' => $difficulty, 'tags' => $tags, 'sources' => qgSources($refs),
    ];
}

function qgOutput(): string
{
    return test()->qgPack.'/out.json';
}

it('uses a fixture snapshot without errors', function () {
    expect(CatalogueSnapshot::load(CatalogueFixture::make(from: 'quickfire'))->errors())->toBe([]);
});

it('writes the same bytes on every run', function () {
    $snapshot = CatalogueFixture::make(from: 'quickfire');
    $second = test()->qgPack.'/second.json';

    $this->artisan('content:generate-quickfire', ['--catalogue' => $snapshot, '--out' => qgOutput()])->assertSuccessful();
    $this->artisan('content:generate-quickfire', ['--catalogue' => $snapshot, '--out' => $second])->assertSuccessful();

    $json = File::get(qgOutput());
    expect($json)->toBe(File::get($second))
        ->and($json)->toStartWith("[\n  {\n    \"key\": \"gen-")
        ->and($json)->toEndWith("\n  }\n]\n");
    $keys = array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'key');
    $sorted = $keys;
    sort($sorted, SORT_STRING);
    expect($keys)->toBe($sorted)->and($keys)->toHaveCount(16);
});

it('makes one question per confirmed fact of each family', function () {
    ['items' => $items, 'counts' => $counts] = qgGenerate();

    expect(array_keys($items))->toBe([
        'gen-participant-q189571', 'gen-participant-q284163', 'gen-participant-q990503', 'gen-participant-q990504',
        'gen-result-2016-06-11-q47762-q134479', 'gen-result-2016-06-12-q47774-q43310',
        'gen-result-2022-11-25-q79800-q47762', 'gen-result-2022-12-10-q134479-q47774',
        'gen-result-2022-12-13-q79800-q134479', 'gen-result-2022-12-18-q79800-q47774',
        'gen-scorer-2022-11-25-q79800-q47762', 'gen-scorer-2022-12-18-q79800-q47774',
        'gen-shootout-2022-12-10-q134479-q47774', 'gen-shootout-2022-12-18-q79800-q47774',
        'gen-winner-q284163', 'gen-winner-q990503',
    ])->and($counts)->toBe([
        'family:result' => 6, 'family:winner' => 2, 'family:shootout' => 2, 'family:scorer' => 2, 'family:participant' => 4,
        'level:1' => 9, 'level:2' => 5, 'level:3' => 2,
        // The winners of the 3-club league and of the 2008 Champions League, the 3-club league's participants and
        // France's scorers in the final (a squad of one) have no three wrong options.
        'skipped:distractors' => 4, 'skipped:no_name' => 0, 'skipped:round' => 0, 'skipped:too_long' => 0,
        'skipped:hand_written' => 0, 'skipped:duplicate' => 0,
    ]);
});

it('makes no question from a single or a conflicting fact', function () {
    $items = qgGenerate()['items'];

    expect($items)->not->toHaveKeys([
        // only openfootball
        'gen-result-2022-11-23-q43310-q83459',
        // the sources give another score
        'gen-result-2022-11-27-q47762-q83459',
        // only martj42
        'gen-result-1986-06-29-q79800-q43310',
        // Wikidata names another winner than the table
        'gen-winner-q990504',
    ]);
});

it('makes the result question of the 2022 final', function () {
    expect(qgGenerate()['items']['gen-result-2022-12-18-q79800-q47774'])->toBe(qgItem(
        'gen-result-2022-12-18-q79800-q47774',
        'What was the score of Argentina v France in the FIFA World Cup final on 18 December 2022, after extra time?',
        ['3–2', '2–3', '4–4', '3–3'], '3–3', 1,
        ['Q142', 'Q414', 'Q19317', 'Q47774', 'Q79800', 'Q284163'],
        [QG_WCJ.'#/matches/63', QG_MJ.':results.csv#L44001'],
    ));
});

it('never offers the answer twice or the 90-minute score as a wrong result', function () {
    // 3-2 after 90 minutes would be one of the three wrong options of this key.
    $items = qgGenerate(['openfootball/matches' => qgWhere(
        fn (array $m) => $m['ref'] === QG_WCJ.'#/matches/63',
        fn (array $m) => [...$m, 'score' => [3, 2]],
    )])['items'];

    expect($items['gen-result-2022-12-18-q79800-q47774']['options'])->toHaveCount(4)->toContain('3–3')->not->toContain('3–2');
    foreach (qgGenerate()['items'] as $key => $item) {
        if (str_starts_with($key, 'gen-result-')) {
            expect(array_count_values($item['options'])[$item['answer']])->toBe(1);
            foreach ($item['options'] as $option) {
                expect($option)->toMatch('/^\d+–\d+$/u');
            }
        }
    }
});

it('makes the winner question of a league season from the clubs behind in the table', function () {
    expect(qgGenerate()['items']['gen-winner-q990503'])->toBe(qgItem(
        'gen-winner-q990503',
        'Who won the 2016–17 La Liga?',
        ['FC Barcelona', 'Fixture Dinamo', 'Fixture Wanderers', 'Real Madrid CF'], 'FC Barcelona', 1,
        ['Q7156', 'Q324867', 'Q990503'],
        ['Q990503$fixture-winner', QG_LL.':2016-17/es.1.json'],
    ));
});

it('makes the winner question of a tournament with the loser of the final among the options', function () {
    expect(qgGenerate()['items']['gen-winner-q284163'])->toBe(qgItem(
        'gen-winner-q284163',
        'Who won the FIFA World Cup held in 2022?',
        ['England', 'France', 'Brazil', 'Argentina'], 'Argentina', 1,
        ['Q414', 'Q19317', 'Q79800', 'Q284163'],
        ['Q284163$fbd3c248-4fbb-0f70-7d3b-adaf95e80999', QG_WCJ.'#/matches/63'],
    ));
});

it('makes the shootout question and never offers a team that also beat the loser on penalties', function () {
    $items = qgGenerate()['items'];

    expect($items['gen-shootout-2022-12-18-q79800-q47774'])->toBe(qgItem(
        'gen-shootout-2022-12-18-q79800-q47774',
        'Who beat France on penalties in the FIFA World Cup final on 18 December 2022?',
        // Croatia beat France on penalties in the quarter-final, so it is left out.
        ['England', 'Germany', 'Argentina', 'Brazil'], 'Argentina', 1,
        ['Q142', 'Q414', 'Q19317', 'Q47774', 'Q79800', 'Q284163'],
        [QG_WCJ.'#/matches/63', QG_MJ.':shootouts.csv#L600'],
    ))->and($items['gen-shootout-2022-12-10-q134479-q47774']['options'])->toBe(['England', 'Brazil', 'Germany', 'Croatia']);
});

it('makes the scorer question from the squad players who did not score', function () {
    expect(qgGenerate()['items']['gen-scorer-2022-11-25-q79800-q47762'])->toBe(qgItem(
        'gen-scorer-2022-11-25-q79800-q47762',
        'Which of these players scored for Argentina against England in the FIFA World Cup group stage on 25 November 2022?',
        ['Fixture Winger', 'Ángel Di María', 'Fixture Defender', 'Lionel Messi'], 'Lionel Messi', 1,
        ['Q21', 'Q414', 'Q615', 'Q19317', 'Q47762', 'Q79800', 'Q284163'],
        [QG_WCJ.'#/matches/10/goals1/0', QG_MJ.':goalscorers.csv#L9100'],
    ));
});

it('never offers a player who scored in either source', function () {
    // Without the winger two squad players are left who did not score: the own goal scorers, one given by openfootball
    // only and one by martj42 only, and the second scorer are never offered.
    ['items' => $items, 'counts' => $counts] = qgGenerate(['openfootball/squads' => fn (array $lines) => array_values(
        array_filter($lines, fn (array $line) => $line['person'] !== 'Q990314'),
    )]);

    expect($items)->not->toHaveKey('gen-scorer-2022-11-25-q79800-q47762')
        ->and($counts['skipped:distractors'])->toBe(5);
});

it('makes no scorer question for a team with an unconfirmed or missing goal', function () {
    $items = qgGenerate()['items'];

    // England's own goals are single facts; Argentina's goals against Croatia differ between the sources.
    expect($items)->not->toHaveKeys(['gen-scorer-2022-11-25-q47762-q79800', 'gen-scorer-2022-12-13-q79800-q134479']);

    $without = qgGenerate(['openfootball/goals' => fn (array $lines) => array_values(
        array_filter($lines, fn (array $line) => $line['ref'] !== QG_WCJ.'#/matches/10/goals1/1'),
    ), 'martj42/goals' => fn (array $lines) => array_values(
        array_filter($lines, fn (array $line) => $line['ref'] !== QG_MJ.':goalscorers.csv#L9101'),
    )])['items'];

    expect($without)->not->toHaveKey('gen-scorer-2022-11-25-q79800-q47762');
});

it('makes the participant question of a league season from clubs of the nearest seasons', function () {
    expect(qgGenerate()['items']['gen-participant-q990503'])->toBe(qgItem(
        'gen-participant-q990503',
        'Which of these teams played in the 2016–17 La Liga?',
        ['Fixture Dinamo', 'Borussia Dortmund', 'AFC Ajax', 'FC Bayern Munich'], 'Fixture Dinamo', 3,
        ['Q324867', 'Q990203', 'Q990503'],
        ['Q990503$fixture-team-3', QG_LL.':2016-17/es.1.json#/matches/1'],
    ));
});

it('never offers a team that played in the edition and needs a complete team list', function () {
    $items = qgGenerate()['items'];

    expect($items['gen-participant-q284163']['question'])->toBe('Which of these teams played at the FIFA World Cup held in 2022?')
        ->and($items['gen-participant-q284163']['options'])->toBe(['Belgium', 'England', 'Poland', 'Spain'])
        ->and($items['gen-participant-q284163']['answer'])->toBe('England')
        ->and($items['gen-participant-q189571']['options'])->toBe(['Germany', 'Sweden', 'Poland', 'Spain'])
        ->and($items['gen-participant-q189571']['answer'])->toBe('Germany')
        // Neither the 3-club league (no other season) nor the Champions League.
        ->and($items)->not->toHaveKeys(['gen-participant-q990501', 'gen-participant-q990502', 'gen-participant-q170645']);

    // Belgium listed by Wikidata only: the list of 2022 is not complete any more.
    $changed = qgGenerate(['editions' => qgWhere(
        fn (array $e) => $e['qid'] === 'Q284163',
        fn (array $e) => [...$e, 'teams' => [...$e['teams'], ['team' => 'Q166776', 'ref' => 'Q284163$fixture-team-belgium']]],
    )])['items'];

    expect($changed)->not->toHaveKey('gen-participant-q284163')->toHaveKey('gen-participant-q189571');
});

it('offers only wrong options of the answer\'s kind', function () {
    $items = qgGenerate()['items'];
    $names = fn (string $file) => array_column(CatalogueFixture::lines($file, 'quickfire'), 'name', 'qid');
    $nations = $names('nations');
    $teams = array_map(fn (array $t) => $nations[$t['nation']], array_column(CatalogueFixture::lines('national_teams', 'quickfire'), null, 'qid'));
    $clubs = array_values($names('clubs'));
    $people = array_values($names('people'));

    foreach ($items as $key => $item) {
        $family = explode('-', $key)[1];
        $kind = match (true) {
            $family === 'result' => null,
            $family === 'scorer' => $people,
            in_array($key, ['gen-winner-q990503', 'gen-participant-q990503', 'gen-participant-q990504'], true) => $clubs,
            default => array_values($teams),
        };
        if ($kind !== null) {
            expect(array_diff($item['options'], $kind))->toBe([], $key);
        }
    }
});

it('gives every item four distinct options, its answer among them, and a short question', function () {
    foreach (qgGenerate()['items'] as $key => $item) {
        $norms = array_map(TextNormalizer::norm(...), $item['options']);

        expect(array_keys($item))->toBe(QG_KEYS)
            ->and($key)->toMatch('/^gen-[a-z0-9]+(-[a-z0-9]+)*$/')
            ->and(mb_strlen($key))->toBeLessThanOrEqual(150)
            ->and($item['options'])->toHaveCount(4)
            ->and(array_unique($norms))->toHaveCount(4)
            ->and(array_keys($norms, TextNormalizer::norm($item['answer']), true))->toHaveCount(1)
            ->and($item['options'])->toContain($item['answer'])
            ->and(mb_strlen($item['question']))->toBeLessThanOrEqual(255)
            ->and($item['context'])->toBeNull()
            ->and($item['facts_as_of'])->toBeNull()
            ->and($item['difficulty'])->toBeIn([1, 2, 3])
            ->and($item['tags'])->not->toBeEmpty()
            ->and(array_unique($item['tags']))->toHaveCount(count($item['tags']));
    }
});

it('takes at least two sources of every item from the catalogue refs', function () {
    $dir = CatalogueFixture::make(from: 'quickfire');
    $content = '';
    foreach (File::allFiles($dir) as $file) {
        $content .= $file->getContents();
    }

    foreach (qgGenerate()['items'] as $item) {
        expect(count($item['sources']))->toBeGreaterThanOrEqual(2);
        foreach ($item['sources'] as $source) {
            $ref = $source['note'];
            // A league table's ref is its file, the match refs without the fragment.
            expect($content)->toContain(str_contains($ref, '#') || str_contains($ref, '$') ? "\"$ref\"" : "\"$ref#")
                ->and($source['url'])->toBe(SourceRefs::url($ref))
                ->and($source['url'])->toStartWith('https://');
        }
    }
});

it('turns a ref into its URL', function (string $ref, string $url) {
    expect(SourceRefs::url($ref))->toBe($url);
})->with([
    'line' => [
        'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L44001',
        'https://github.com/martj42/international_results/blob/ca84241bb3eed854a1956a2fab442fe4daad40dd/results.csv#L44001',
    ],
    'pointer' => [
        QG_WCJ.'#/matches/63/goals1/0',
        'https://github.com/openfootball/worldcup.json/blob/516d3825c3bd23fdc298c4014e84bde78f2d4965/2022/worldcup-full.json',
    ],
    'file of a league table' => [
        QG_LL.':2016-17/es.1.json',
        'https://github.com/openfootball/football.json/blob/e6744429ee395bc86f247348c6184bb08d4eb361/2016-17/es.1.json',
    ],
    'Wikidata statement' => ['Q284163$fbd3c248-4fbb-0f70-7d3b-adaf95e80999', 'https://www.wikidata.org/wiki/Q284163'],
]);

it('refuses a ref it does not know', function (string $ref) {
    SourceRefs::url($ref);
})->with(['openfootball/euro@abc:x.txt#L1', 'https://example.org', 'Q1'])->throws(InvalidArgumentException::class);

it('changes only the item of a changed fact, never a key', function () {
    $before = qgGenerate()['items'];
    $score = fn (array $m) => [...$m, 'score' => [2, 0]];
    $match = fn (array $m) => $m['date'] === '2016-06-11';
    $after = qgGenerate(['openfootball/matches' => qgWhere($match, $score), 'martj42/matches' => qgWhere($match, $score)])['items'];

    expect(array_keys($after))->toBe(array_keys($before));
    $changed = array_keys(array_filter($after, fn (array $item, string $key) => $item !== $before[$key], ARRAY_FILTER_USE_BOTH));
    expect($changed)->toBe(['gen-result-2016-06-11-q47762-q134479']);

    $key = $changed[0];
    expect($before[$key]['answer'])->toBe('3–0')
        ->and($before[$key]['options'])->toBe(['3–1', '3–2', '4–0', '3–0'])
        ->and($after[$key]['answer'])->toBe('2–0')
        ->and($after[$key]['options'])->toBe(['1–0', '2–1', '3–1', '2–0']);
    foreach (['key', 'context', 'question', 'facts_as_of', 'difficulty', 'tags', 'sources'] as $field) {
        expect($after[$key][$field])->toBe($before[$key][$field]);
    }
});

it('computes the difficulty from the less known team, the answer or the scorer', function () {
    $levels = array_map(fn (array $item) => $item['difficulty'], qgGenerate()['items']);

    expect($levels)->toBe([
        'gen-participant-q189571' => 2, 'gen-participant-q284163' => 1, 'gen-participant-q990503' => 3, 'gen-participant-q990504' => 2,
        'gen-result-2016-06-11-q47762-q134479' => 3, 'gen-result-2016-06-12-q47774-q43310' => 2,
        'gen-result-2022-11-25-q79800-q47762' => 1, 'gen-result-2022-12-10-q134479-q47774' => 2,
        'gen-result-2022-12-13-q79800-q134479' => 2, 'gen-result-2022-12-18-q79800-q47774' => 1,
        'gen-scorer-2022-11-25-q79800-q47762' => 1, 'gen-scorer-2022-12-18-q79800-q47774' => 1,
        'gen-shootout-2022-12-10-q134479-q47774' => 1, 'gen-shootout-2022-12-18-q79800-q47774' => 1,
        'gen-winner-q284163' => 1, 'gen-winner-q990503' => 1,
    ]);
});

it('counts no popularity without sitelinks.jsonl', function () {
    $items = qgGenerate(['sitelinks' => null])['items'];

    // Argentina v France of the final: both teams were over 100 sitelinks.
    expect($items['gen-result-2022-12-18-q79800-q47774']['difficulty'])->toBe(2);
});

it('prefers pack names, cuts a club\'s F.C. and uses the martj42 name of a team on the date', function () {
    qgPack(entities: [['qid' => 'Q615', 'kind' => 'person', 'name' => 'Leo Messi'], ['qid' => 'Q7156', 'kind' => 'club', 'name' => 'Barça']]);
    $items = qgGenerate([
        'clubs' => qgWhere(
            fn (array $c) => in_array($c['qid'], ['Q990203', 'Q990204'], true),
            fn (array $c) => [...$c, 'name' => $c['name'].($c['qid'] === 'Q990203' ? ' F.C.' : ' FC')],
        ),
        'martj42/team_names' => fn (array $lines) => [...$lines, [
            'team' => 'Q134479', 'name' => 'Fixture Croatia', 'from' => '2022-12-01', 'to' => null,
            'ref' => QG_MJ.':former_names.csv#L60', 'retrieved' => '2026-12-02',
        ]],
    ])['items'];

    expect($items['gen-scorer-2022-12-18-q79800-q47774']['answer'])->toBe('Leo Messi')
        ->and($items['gen-winner-q990503']['answer'])->toBe('Barça')
        ->and($items['gen-winner-q990503']['options'])->toContain('Fixture Dinamo', 'Fixture Wanderers')
        ->and($items['gen-shootout-2022-12-10-q134479-q47774']['answer'])->toBe('Fixture Croatia')
        ->and($items['gen-result-2016-06-11-q47762-q134479']['question'])
        ->toBe('What was the score of England v Croatia in the UEFA European Championship group stage on 11 June 2016?');
});

it('skips only the winner question that a hand-written question of the same edition already answers', function () {
    qgPack([['key' => 'world-cup-2022-winner', 'question' => 'Which country won the 2022 World Cup?', 'answer' => 'ARGENTINA', 'tags' => ['Q19317', 'Q284163']]]);
    ['items' => $items, 'counts' => $counts] = qgGenerate();

    // The final's shootout has the same answer in the same edition but asks something else; another edition's winner
    // is not touched.
    expect($items)->not->toHaveKey('gen-winner-q284163')
        ->toHaveKeys(['gen-winner-q990503', 'gen-shootout-2022-12-18-q79800-q47774'])
        ->and($counts['skipped:hand_written'])->toBe(1);
});

it('skips a question asked already, the hand-written one or the lower key first', function () {
    qgPack([['key' => 'liga-2017', 'question' => 'Who won the 2016-17 La Liga?', 'answer' => 'Real Madrid']]);
    $names = fn (string $team, string $name) => [
        'team' => $team, 'name' => $name, 'from' => '2016-06-01', 'to' => '2016-06-30',
        'ref' => QG_MJ.':former_names.csv#L7'.mb_substr($team, 1, 3), 'retrieved' => '2026-12-02',
    ];
    $moved = fn (array $m) => $m['date'] === '2016-06-12';
    $day = fn (array $m) => [...$m, 'date' => '2016-06-11'];
    ['items' => $items, 'counts' => $counts] = qgGenerate([
        'martj42/team_names' => fn (array $lines) => [...$lines, $names('Q47774', 'England'), $names('Q43310', 'Croatia')],
        'openfootball/matches' => qgWhere($moved, $day),
        'martj42/matches' => qgWhere($moved, $day),
    ]);

    expect($items)->not->toHaveKeys(['gen-winner-q990503', 'gen-result-2016-06-11-q47774-q43310'])
        ->toHaveKey('gen-result-2016-06-11-q47762-q134479')
        ->and($counts['skipped:duplicate'])->toBe(2);
});

it('skips a question that is too long', function () {
    $long = fn (string $team, string $letter) => [
        'team' => $team, 'name' => str_repeat($letter, 150), 'from' => '2016-01-01', 'to' => '2016-12-31',
        'ref' => QG_MJ.':former_names.csv#L8'.mb_substr($team, 1, 3), 'retrieved' => '2026-12-02',
    ];
    ['items' => $items, 'counts' => $counts] = qgGenerate([
        'martj42/team_names' => fn (array $lines) => [...$lines, $long('Q47762', 'a'), $long('Q134479', 'b')],
    ]);

    expect($items)->not->toHaveKey('gen-result-2016-06-11-q47762-q134479')
        ->and($counts['skipped:too_long'])->toBe(1);
});

it('skips a match of an unknown round', function () {
    ['items' => $items, 'counts' => $counts] = qgGenerate(['openfootball/matches' => qgWhere(
        fn (array $m) => $m['date'] === '2016-06-11',
        fn (array $m) => [...$m, 'round' => 'Matchday 1'],
    )]);

    expect($items)->not->toHaveKey('gen-result-2016-06-11-q47762-q134479')
        ->and($counts['skipped:round'])->toBe(1);
});

it('skips what has a team without a name', function () {
    ['items' => $items, 'counts' => $counts] = qgGenerate(['national_teams' => qgWhere(
        fn (array $t) => $t['qid'] === 'Q43310',
        fn (array $t) => [...$t, 'nation' => null],
    )]);

    // France v Germany and the Euro 2016 participant question (its answer is Germany).
    expect($items)->not->toHaveKeys(['gen-result-2016-06-12-q47774-q43310', 'gen-participant-q189571'])
        ->and($counts['skipped:no_name'])->toBe(2);
});

it('words every round', function (string $round, ?string $phrase) {
    expect(QuickfireGenerator::roundPhrase($round))->toBe($phrase);
})->with([
    ['Final', 'final'], ['Final, Replay', 'final replay'], ['Semi-final', 'semi-final'], ['Semi-finals', 'semi-final'],
    ['Quarter-final', 'quarter-final'], ['Quarter-finals', 'quarter-final'], ['Round of 16', 'round of 16'],
    ['Round of 32', 'round of 32'], ['Third place play-off', 'third-place match'], ['Match for third place', 'third-place match'],
    ['Play-off for third place', 'third-place match'], ['Bronze final', 'third-place match'], ['Final Round', 'final round'],
    ['Group Matches, Group 1', 'group stage'], ['Group A', 'group stage'], ['Group 2', 'group stage'],
    ['First stage, Group H', 'group stage'], ['First Stage, Group L', 'group stage'], ['Group Stage, Group B', 'group stage'],
    ['Second Round, Group A', 'second round'], ['1st Round', 'first round'], ['Preliminary Round', 'preliminary round'],
    ['Matchday 3', null], ['Playoffs, Matchday 1', null],
]);

it('words every World Cup and Euro round of the committed snapshot', function () {
    $unknown = [];
    foreach (JsonLines::read(database_path('catalogue/openfootball/matches.jsonl')) as $match) {
        if (in_array($match['competition'], ['world_cup', 'euro'], true) && QuickfireGenerator::roundPhrase($match['round']) === null) {
            $unknown[$match['round']] = true;
        }
    }

    expect(array_keys($unknown))->toBe([]);
});

it('prints the counts and writes into the content pack by default', function () {
    $snapshot = CatalogueFixture::make(from: 'quickfire');
    $path = test()->qgPack.'/quickfire-generated.json';

    $exit = Artisan::call('content:generate-quickfire', ['--catalogue' => $snapshot]);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain(
            'result: 6', 'winner: 2', 'shootout: 2', 'scorer: 2', 'participant: 4',
            '1: 9', '2: 5', '3: 2', 'distractors: 4', 'duplicate: 0', "Wrote {$path} (16 items)",
        )
        ->and(File::exists($path))->toBeTrue()
        ->and(ini_get('memory_limit'))->toBe(CatalogueFetch::MEMORY_LIMIT);
});

it('runs only locally', function () {
    $this->app['env'] = 'production';

    $this->artisan('content:generate-quickfire', ['--catalogue' => CatalogueFixture::make(from: 'quickfire'), '--out' => qgOutput()])
        ->expectsOutputToContain('content:generate-quickfire runs only locally (APP_ENV local); servers sync the committed pack with content:sync.')
        ->assertFailed();

    expect(File::exists(qgOutput()))->toBeFalse();
});

it('writes nothing from a snapshot with errors', function () {
    $snapshot = CatalogueFixture::make(['people' => fn (array $lines) => array_values(
        array_filter($lines, fn (array $line) => $line['qid'] !== 'Q615'),
    )], from: 'quickfire');

    $this->artisan('content:generate-quickfire', ['--catalogue' => $snapshot, '--out' => qgOutput()])
        ->expectsOutputToContain('Nothing written:')
        ->assertFailed();

    expect(File::exists(qgOutput()))->toBeFalse();
});
