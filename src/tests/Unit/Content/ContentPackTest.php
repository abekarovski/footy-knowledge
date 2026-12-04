<?php

use App\Content\ContentPack;
use App\Content\Wikidata\WikidataClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\ContentPackFixture;
use Tests\TestCase;

// Needs the app for config() and Http, not the database.
uses(TestCase::class);

afterEach(fn () => ContentPackFixture::cleanup());

/**
 * The pack's errors for a copy of the valid fixture with $changes applied.
 *
 * @param  array<string, (callable(mixed): mixed)|null>  $changes
 * @return list<string>
 */
function packErrors(array $changes): array
{
    return ContentPack::load(ContentPackFixture::make($changes))->errors();
}

/**
 * @param  array<string, mixed>  $item
 * @return array<string, mixed>
 */
function withOneSource(array $item): array
{
    $item['sources'] = array_slice($item['sources'], 0, 1);

    return $item;
}

it('loads the valid fixture pack without errors or warnings', function () {
    $pack = ContentPack::load(ContentPackFixture::DIR.'/valid');

    expect($pack->errors())->toBe([])
        ->and($pack->warnings())->toBe([])
        ->and($pack->entities())->toHaveCount(21)
        ->and($pack->quickfire())->toHaveCount(11)
        ->and($pack->connections())->toHaveCount(1)
        ->and($pack->stepByStep())->toHaveCount(1)
        ->and($pack->associations())->toHaveCount(1)
        ->and($pack->words())->toBe(['FIXTURES', 'GOALPOST', 'NET']);
});

it('fails on a missing pack file and on a file that is not JSON', function () {
    $pack = ContentPack::load(ContentPackFixture::make(['words' => null], ['quickfire.json' => '[{"key": ']));

    expect($pack->errors())->toContain('words.json: missing')
        ->and(implode("\n", $pack->errors()))->toContain('quickfire.json: not valid JSON');
});

it('fails on a duplicate key within a pack file and names the key and the file', function () {
    $errors = packErrors(['quickfire' => function (array $items) {
        $items[1]['key'] = $items[0]['key'];

        return $items;
    }]);

    expect($errors)->toBe(['quickfire.json: duplicate key "fixture-question-one"']);
});

it('fails on a duplicate qid across entities', function () {
    $errors = packErrors(['entities' => function (array $entities) {
        $entities[1]['qid'] = $entities[0]['qid'];

        return $entities;
    }]);

    // The second player's qid is gone, so the puzzles that use it name it as unknown too.
    expect($errors)->toContain('entities.json: duplicate qid "Q900001"');
});

it('fails on a QID that is not in entities.json', function (string $file, Closure $change, string $error) {
    expect(packErrors([$file => $change]))->toBe([$error]);
})->with([
    'connections' => ['connections', function (array $sets) {
        $sets[0]['pairs'][2]['left'] = 'Q123456789';

        return $sets;
    }, 'connections.json: "fixture-player-nation" uses unknown qid "Q123456789"'],
    'step by step' => ['step_by_step', function (array $puzzles) {
        $puzzles[0]['answer'] = 'Q42';

        return $puzzles;
    }, 'step_by_step.json: "fixture-club" uses unknown qid "Q42"'],
    'associations' => ['associations', function (array $puzzles) {
        $puzzles[0]['columns'][3]['answer'] = 'Q7';

        return $puzzles;
    }, 'associations.json: "fixture-association" uses unknown qid "Q7"'],
]);

it('fails on an item or step with fewer than 2 sources', function (string $file, Closure $change, string $error) {
    expect(packErrors([$file => $change]))->toBe([$error]);
})->with([
    'quickfire question' => ['quickfire', function (array $items) {
        $items[1] = withOneSource($items[1]);

        return $items;
    }, 'quickfire.json: "fixture-question-two" needs at least 2 sources, has 1'],
    'connections pair' => ['connections', function (array $sets) {
        $sets[0]['pairs'][4] = withOneSource($sets[0]['pairs'][4]);

        return $sets;
    }, 'connections.json: "fixture-player-nation" pair 5 needs at least 2 sources, has 1'],
    'step' => ['step_by_step', function (array $puzzles) {
        $puzzles[0]['steps'][2]['sources'] = [];

        return $puzzles;
    }, 'step_by_step.json: "fixture-club" step 3 needs at least 2 sources, has 0'],
    'associations column' => ['associations', function (array $puzzles) {
        $puzzles[0]['columns'][1] = withOneSource($puzzles[0]['columns'][1]);

        return $puzzles;
    }, 'associations.json: "fixture-association" column B needs at least 2 sources, has 1'],
]);

it('fails on an item with no source on a primary domain', function () {
    // example.org and its subdomains count; every fixture item has one example.org and one example.com source.
    config(['content.primary_domains' => ['example.org']]);
    $subdomain = packErrors(['quickfire' => function (array $items) {
        $items[0]['sources'][0]['url'] = 'https://www.example.org/q1';

        return $items;
    }]);

    config(['content.primary_domains' => ['example.net']]);
    $errors = packErrors([]);

    expect($subdomain)->toBe([])
        ->and($errors)->toContain('quickfire.json: "fixture-question-one" has no source on a primary domain (example.net)')
        ->and($errors)->toContain('connections.json: "fixture-player-nation" pair 1 has no source on a primary domain (example.net)')
        ->and($errors)->toContain('step_by_step.json: "fixture-club" step 7 has no source on a primary domain (example.net)')
        ->and($errors)->toContain('associations.json: "fixture-association" column D has no source on a primary domain (example.net)')
        // 11 questions + 10 pairs + 7 steps + 4 columns
        ->and($errors)->toHaveCount(32);
});

it('fails on a Quickfire answer that matches no option', function () {
    $errors = packErrors(['quickfire' => function (array $items) {
        $items[0]['answer'] = 'Epsilon';

        return $items;
    }]);

    expect($errors)->toBe(['quickfire.json: "fixture-question-one" answer "Epsilon" matches no option']);
});

it('fails on a Quickfire answer that matches two options', function () {
    $errors = packErrors(['quickfire' => function (array $items) {
        $items[0]['options'] = ['Alpha', 'Beta', 'beta!', 'Delta'];

        return $items;
    }]);

    expect($errors)->toBe(['quickfire.json: "fixture-question-one" answer "Beta" matches 2 options']);
});

it('fails on a word that is not A to Z or not 2 to 12 letters', function (string $word) {
    $errors = packErrors(['words' => fn (array $words) => [...$words, $word]]);

    expect($errors)->toBe(["words.json: \"$word\" is not 2 to 12 letters A to Z"]);
})->with(['Goal', 'A', 'THIRTEENCHARS', 'HAT-TRICK', '4-4-2', 'ĆORLUKA']);

it('fails on a duplicate word', function () {
    expect(packErrors(['words' => fn (array $words) => [...$words, 'NET']]))->toBe(['words.json: duplicate word "NET"']);
});

it('fails on an unknown alias type', function (string $type) {
    $errors = packErrors(['entities' => function (array $entities) use ($type) {
        $entities[20]['aliases'][1]['type'] = $type;

        return $entities;
    }]);

    expect($errors)->toBe(["entities.json: \"Q700001\" alias \"The Fixtures\" has unknown type \"$type\""]);
})->with(['legend', 'name']);

it('fails on a name or alias longer than entity_aliases.alias_norm after norm()', function (string $field) {
    // 76 characters, 152 after norm() (ß becomes ss): within the raw limit of 150, over it once normalised.
    $long = str_repeat('ß', 76);
    $errors = packErrors(['entities' => function (array $entities) use ($field, $long) {
        if ($field === 'name') {
            $entities[20]['name'] = $long;
        } else {
            $entities[20]['aliases'][1]['alias'] = $long;
        }

        return $entities;
    }]);

    expect($errors)->toBe([
        "entities.json: \"Q700001\" $field \"$long\" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm)",
    ]);
})->with(['name', 'alias']);

it('accepts a name or alias exactly as long as entity_aliases.alias_norm after norm()', function (string $field) {
    // 75 characters, 150 after norm().
    $errors = packErrors(['entities' => function (array $entities) use ($field) {
        if ($field === 'name') {
            $entities[20]['name'] = str_repeat('ß', 75);
        } else {
            $entities[20]['aliases'][1]['alias'] = str_repeat('ß', 75);
        }

        return $entities;
    }]);

    expect($errors)->toBe([]);
})->with(['name', 'alias']);

/**
 * The valid fixture's entities plus a Fixture Cup competition (Q600001), a Fixture League (Q600002) and $extra.
 *
 * @param  list<array<string, mixed>>  $extra
 * @return Closure(list<array<string, mixed>>): list<array<string, mixed>>
 */
function withCompetitions(array $extra = []): Closure
{
    return fn (array $entities) => [
        ...$entities,
        ['qid' => 'Q600001', 'kind' => 'competition', 'type' => 'cup', 'name' => 'Fixture Cup', 'aliases' => []],
        ['qid' => 'Q600002', 'kind' => 'competition', 'type' => 'league', 'name' => 'Fixture League', 'aliases' => []],
        ...$extra,
    ];
}

it('accepts a competition with a type of every competition type', function (string $type) {
    $pack = ContentPack::load(ContentPackFixture::make(['entities' => fn (array $entities) => [
        ...$entities, ['qid' => 'Q600001', 'kind' => 'competition', 'type' => $type, 'name' => 'Fixture Cup', 'aliases' => []],
    ]]));

    expect($pack->errors())->toBe([])
        ->and($pack->entities()[21]['type'])->toBe($type);
})->with(['league', 'cup', 'continental', 'international', 'award']);

it('fails on a competition without a type or with an unknown type, and on a type on another kind', function (array $entity, string $error) {
    expect(packErrors(['entities' => fn (array $entities) => [...$entities, $entity]]))->toBe([$error]);
})->with([
    'competition without type' => [
        ['qid' => 'Q600001', 'kind' => 'competition', 'name' => 'Fixture Cup', 'aliases' => []],
        'entities.json: "Q600001" is a competition and needs a type (league, cup, continental, international or award)',
    ],
    'competition with an unknown type' => [
        ['qid' => 'Q600001', 'kind' => 'competition', 'type' => 'friendly', 'name' => 'Fixture Cup', 'aliases' => []],
        'entities.json: "Q600001" has unknown type "friendly" (league, cup, continental, international or award)',
    ],
    'type on a club' => [
        ['qid' => 'Q700002', 'kind' => 'club', 'type' => 'league', 'name' => 'Second Fixture Club', 'aliases' => []],
        'entities.json: "Q700002" has a type, which only a competition takes',
    ],
]);

it('fails on an entity of kind edition or national_team, which the pack cannot hold', function (string $kind, string $error) {
    $errors = packErrors(['entities' => fn (array $entities) => [...$entities, ['qid' => 'Q600001', 'kind' => $kind, 'name' => 'Fixture Team', 'aliases' => []]]]);

    expect($errors)->toBe([$error]);
})->with([
    'edition' => ['edition', 'entities.json: "Q600001" has kind "edition", which the pack cannot hold (an edition needs a competition and a season, which the pack format does not carry)'],
    'national_team' => ['national_team', 'entities.json: "Q600001" has kind "national_team", which the pack cannot hold (national_teams.gender has no value in the pack format)'],
]);

it('accepts a competition or club context on each of the four games', function (string $file, string $method, string $context) {
    $pack = ContentPack::load(ContentPackFixture::make([
        'entities' => withCompetitions(),
        $file => function (array $items) use ($context) {
            $items[0]['context'] = $context;

            return $items;
        },
    ]));

    expect($pack->errors())->toBe([])
        ->and($pack->{$method}()[0]['context'])->toBe($context);
})->with([
    'quickfire' => ['quickfire', 'quickfire', 'Q600001'],
    'connections' => ['connections', 'connections', 'Q600002'],
    'step by step' => ['step_by_step', 'stepByStep', 'Q700001'],
    'associations' => ['associations', 'associations', 'Q600001'],
]);

it('fails on a context with an unknown QID or of a kind a context cannot be', function (string $file, string $context, string $error) {
    $errors = packErrors([
        'entities' => withCompetitions(),
        $file => function (array $items) use ($context) {
            $items[0]['context'] = $context;

            return $items;
        },
    ]);

    expect($errors)->toBe([$error]);
})->with([
    'unknown qid' => ['quickfire', 'Q123456789', 'quickfire.json: "fixture-question-one" uses unknown qid "Q123456789"'],
    'person' => ['connections', 'Q900001', 'connections.json: "fixture-player-nation" context "Q900001" is a person; a context is a competition, edition, club or national team'],
    'nation' => ['step_by_step', 'Q800001', 'step_by_step.json: "fixture-club" context "Q800001" is a nation; a context is a competition, edition, club or national team'],
    'empty' => ['associations', '', 'associations.json: "fixture-association" context needs a qid'],
]);

it('loads the scopes of scopes.json', function () {
    $scopes = [
        ['slug' => 'fixture-cup', 'name' => 'Fixture Cup', 'kind' => 'competition', 'entity' => 'Q600001'],
        ['slug' => 'fixture-nation', 'name' => 'Fixture Nation', 'kind' => 'nation', 'entity' => 'Q800001'],
        ['slug' => 'fixture-club', 'name' => 'Fixture Club', 'kind' => 'club', 'entity' => 'Q700001'],
        ['slug' => 'fixture-league-since-1992', 'name' => 'Fixture League since 1992', 'kind' => 'era', 'entity' => 'Q600002', 'from_year' => 1992],
        ['slug' => 'fixture-league-90s', 'name' => 'Fixture League in the 90s', 'kind' => 'era', 'entity' => 'Q600002', 'from_year' => 1990, 'to_year' => 1999],
    ];
    $pack = ContentPack::load(ContentPackFixture::make(['entities' => withCompetitions(), 'scopes' => fn () => $scopes]));

    expect($pack->errors())->toBe([])
        ->and($pack->scopes())->toBe($scopes)
        ->and(ContentPack::load(ContentPackFixture::DIR.'/valid')->scopes())->toBe([]);
});

it('fails on a missing scopes.json', function () {
    expect(packErrors(['scopes' => null]))->toBe(['scopes.json: missing']);
});

it('fails on an invalid scope', function (mixed $scope, string $error) {
    $errors = packErrors([
        'entities' => withCompetitions(),
        'scopes' => fn () => [['slug' => 'fixture-cup', 'name' => 'Fixture Cup', 'kind' => 'competition', 'entity' => 'Q600001'], $scope],
    ]);

    expect($errors)->toBe([$error]);
})->with([
    'bad slug' => [
        ['slug' => 'Fixture_Cup', 'name' => 'Fixture Cup', 'kind' => 'competition', 'entity' => 'Q600001'],
        'scopes.json: item 2 has an invalid slug "Fixture_Cup" (lowercase letters, digits and single hyphens, at most 60)',
    ],
    'slug over 60 characters' => [
        ['slug' => str_repeat('a', 61), 'name' => 'Fixture Cup', 'kind' => 'competition', 'entity' => 'Q600001'],
        'scopes.json: item 2 has an invalid slug "'.str_repeat('a', 61).'" (lowercase letters, digits and single hyphens, at most 60)',
    ],
    'duplicate slug' => [
        ['slug' => 'fixture-cup', 'name' => 'Fixture Cup again', 'kind' => 'competition', 'entity' => 'Q600001'],
        'scopes.json: duplicate slug "fixture-cup"',
    ],
    'no name' => [
        ['slug' => 'fixture-two', 'name' => '', 'kind' => 'competition', 'entity' => 'Q600001'],
        'scopes.json: "fixture-two" needs a name of at most 150 characters',
    ],
    'unknown kind' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'league', 'entity' => 'Q600001'],
        'scopes.json: "fixture-two" has unknown kind "league"',
    ],
    'unknown anchor' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'competition', 'entity' => 'Q42'],
        'scopes.json: "fixture-two" uses unknown qid "Q42"',
    ],
    'anchor of the wrong kind' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'nation', 'entity' => 'Q700001'],
        'scopes.json: "fixture-two" entity "Q700001" is a club; a scope of kind nation is anchored on a nation',
    ],
    'era anchored on a club' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'era', 'entity' => 'Q700001', 'from_year' => 1992],
        'scopes.json: "fixture-two" entity "Q700001" is a club; a scope of kind era is anchored on a competition',
    ],
    'era without from_year' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'era', 'entity' => 'Q600002'],
        'scopes.json: "fixture-two" needs a from_year (a year from 1000 to 9999)',
    ],
    'era with a text from_year' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'era', 'entity' => 'Q600002', 'from_year' => '1992'],
        'scopes.json: "fixture-two" needs a from_year (a year from 1000 to 9999)',
    ],
    'to_year before from_year' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'era', 'entity' => 'Q600002', 'from_year' => 1992, 'to_year' => 1991],
        'scopes.json: "fixture-two" to_year must be a year from from_year (1992) to 9999',
    ],
    'years on a competition scope' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'competition', 'entity' => 'Q600002', 'from_year' => 1992],
        'scopes.json: "fixture-two" takes no from_year or to_year (only an era does)',
    ],
    'to_year on a nation scope' => [
        ['slug' => 'fixture-two', 'name' => 'Two', 'kind' => 'nation', 'entity' => 'Q800001', 'to_year' => 2000],
        'scopes.json: "fixture-two" takes no from_year or to_year (only an era does)',
    ],
    'not an object' => ['fixture-two', 'scopes.json: item 2 is not an object'],
]);

it('fails on fewer Quickfire questions than one round asks', function () {
    // The fixture has 11; a round asks config game.quickfire.questions (10).
    $errors = packErrors(['quickfire' => fn (array $items) => array_slice($items, 0, 9)]);

    expect(config('game.quickfire.questions'))->toBe(10)
        ->and($errors)->toBe(['quickfire.json: has 9 questions, a Quickfire round needs at least 10'])
        ->and(packErrors(['quickfire' => fn (array $items) => array_slice($items, 0, 10)]))->toBe([]);
});

it('fails on a puzzle file with no puzzles', function (string $file) {
    expect(packErrors([$file => fn (array $items) => []]))->toBe(["$file.json: has no puzzles, its round needs at least 1"]);
})->with(['connections', 'step_by_step', 'associations']);

it('fails on a word list with no word a Longest Word round can draw its letters from', function () {
    // Seeds are config game.longest_word.seed_min_length to seed_max_length (7 to 10) letters.
    $errors = packErrors(['words' => fn (array $words) => ['NET', 'STRIKE', 'GOALKEEPERS']]);

    expect($errors)->toBe(['words.json: has no word of 7 to 10 letters, a Longest Word round needs one to draw its letters from'])
        ->and(packErrors(['words' => fn (array $words) => ['NET', 'STRIKER']]))->toBe([])
        ->and(packErrors(['words' => fn (array $words) => ['NET', 'GOALKEEPER']]))->toBe([]);
});

it('reports no minimum-count error for a pack file that is missing or not JSON', function () {
    $errors = ContentPack::load(ContentPackFixture::make(['words' => null, 'connections' => null], ['quickfire.json' => '[{"key": ']))->errors();

    expect($errors)->toHaveCount(3)
        ->and($errors)->toContain('words.json: missing')
        ->and($errors)->toContain('connections.json: missing');
});

it('returns every error of a pack with three or more errors in one run', function () {
    $errors = ContentPack::load(ContentPackFixture::DIR.'/broken')->errors();

    expect($errors)->toEqualCanonicalizing([
        'quickfire.json: duplicate key "fixture-question-one"',
        'connections.json: "fixture-player-nation" uses unknown qid "Q123456789"',
        'words.json: "Hat-trick" is not 2 to 12 letters A to Z',
    ]);
});

it('warns about facts_as_of older than stale_after_days without failing', function () {
    config(['content.stale_after_days' => 90]);
    $pack = ContentPack::load(ContentPackFixture::make([
        'quickfire' => function (array $items) {
            $items[0]['facts_as_of'] = now()->subDays(91)->format('Y-m-d');
            $items[1]['facts_as_of'] = now()->subDays(89)->format('Y-m-d');

            return $items;
        },
    ]));

    expect($pack->errors())->toBe([])
        ->and($pack->warnings())->toBe([
            'quickfire.json: "fixture-question-one" facts_as_of '.now()->subDays(91)->format('Y-m-d').' is older than 90 days',
        ]);
});

it('fails on a facts_as_of that is not a YYYY-MM-DD date', function () {
    $errors = packErrors(['quickfire' => function (array $items) {
        $items[0]['facts_as_of'] = '2026-02-30';

        return $items;
    }]);

    expect($errors)->toBe(['quickfire.json: "fixture-question-one" facts_as_of "2026-02-30" is not a YYYY-MM-DD date']);
});

it('warns about a Wikidata label or instance mismatch with --check-qids without failing', function () {
    config(['content.contact_email' => 'content@example.org']);
    ContentPackFixture::useScratchCache();
    $names = collect(ContentPack::load(ContentPackFixture::DIR.'/valid')->entities())->pluck('name', 'qid')->all();
    // Q900002 is labelled differently on Wikidata; Q800003 (a nation) is not an instance of country.
    $labels = [...$names, 'Q900002' => 'Someone Else'];
    Http::fake(function (Request $request) use ($labels) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (str_starts_with($request->url(), 'https://www.wikidata.org/w/api.php')) {
            $entities = [];
            foreach (explode('|', (string) $query['ids']) as $qid) {
                $entities[$qid] = ['id' => $qid, 'lastrevid' => 1, 'labels' => ['en' => ['language' => 'en', 'value' => $labels[$qid]]], 'claims' => []];
            }

            return Http::response(['entities' => $entities]);
        }
        preg_match_all('/wd:(Q\d+) wd:Q\d+/', (string) $query['query'], $matches);
        $bindings = collect($matches[1])->unique()->reject(fn (string $qid) => $qid === 'Q800003')
            ->map(fn (string $qid) => ['item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/$qid"]])->values()->all();

        return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);
    });

    $pack = ContentPack::load(ContentPackFixture::DIR.'/valid');
    $pack->checkQids(app(WikidataClient::class));

    expect($pack->errors())->toBe([])
        ->and($pack->warnings())->toBe([
            'entities.json: "Q900002" (Fixture Player 2) is labelled "Someone Else" on Wikidata',
            'entities.json: "Q800003" (Fixture Nation 3) is not an instance of country (Q6256) or national association football team (Q6979593) on Wikidata',
        ]);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'Q900001'));
});

it('accepts a name that matches an English Wikidata alias instead of the label', function () {
    config(['content.contact_email' => 'content@example.org']);
    ContentPackFixture::useScratchCache();
    // The pack calls Q700001 "Fixture Club"; Wikidata labels it "Fixture Club F.C." with "Fixture Club" as an
    // English alias (like Liverpool / "Liverpool F.C."). Q900001 has neither as label or alias.
    Http::fake(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (str_starts_with($request->url(), 'https://www.wikidata.org/w/api.php')) {
            $entities = [];
            foreach (explode('|', (string) $query['ids']) as $qid) {
                $entities[$qid] = ['id' => $qid, 'lastrevid' => 1, 'labels' => ['en' => ['language' => 'en', 'value' => "Label of $qid"]], 'claims' => []];
            }
            $entities['Q700001']['labels']['en']['value'] = 'Fixture Club F.C.';
            $entities['Q700001']['aliases'] = ['en' => [['language' => 'en', 'value' => 'FIXTURE CLUB!'], ['language' => 'en', 'value' => 'Fixtures']]];
            $entities['Q900001']['aliases'] = ['en' => [['language' => 'en', 'value' => 'Somebody']]];

            return Http::response(['entities' => $entities]);
        }
        preg_match_all('/wd:(Q\d+) wd:Q\d+/', (string) $query['query'], $matches);
        $bindings = collect($matches[1])->unique()
            ->map(fn (string $qid) => ['item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/$qid"]])->values()->all();

        return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);
    });

    $pack = ContentPack::load(ContentPackFixture::DIR.'/valid');
    $pack->checkQids(app(WikidataClient::class));

    expect($pack->errors())->toBe([])
        ->and($pack->warnings())->not->toContain('entities.json: "Q700001" (Fixture Club) is labelled "Fixture Club F.C." on Wikidata')
        ->and($pack->warnings())->toContain('entities.json: "Q900001" (Fixture Player 1) is labelled "Label of Q900001" on Wikidata');
});

it('warns about a QID that Wikidata redirects, with the target QID, and checks the target\'s class', function () {
    config(['content.contact_email' => 'content@example.org']);
    ContentPackFixture::useScratchCache();
    $names = collect(ContentPack::load(ContentPackFixture::DIR.'/valid')->entities())->pluck('name', 'qid')->all();
    // Q900002 was merged into Q123: wbgetentities answers under the id asked for, with the target's id and a
    // redirects entry (the shape of a real response for a redirected item, checked on 2026-11-28).
    Http::fake(function (Request $request) use ($names) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (str_starts_with($request->url(), 'https://www.wikidata.org/w/api.php')) {
            $entities = [];
            foreach (explode('|', (string) $query['ids']) as $qid) {
                $entities[$qid] = ['id' => $qid, 'lastrevid' => 1, 'labels' => ['en' => ['language' => 'en', 'value' => $names[$qid]]], 'claims' => []];
            }
            $entities['Q900002'] = [...$entities['Q900002'], 'id' => 'Q123', 'title' => 'Q123', 'redirects' => ['from' => 'Q900002', 'to' => 'Q123']];

            return Http::response(['entities' => $entities]);
        }
        // Only the redirect target is an instance of its class.
        preg_match_all('/wd:(Q\d+) wd:Q\d+/', (string) $query['query'], $matches);
        $bindings = collect($matches[1])->unique()->reject(fn (string $qid) => $qid === 'Q900002')
            ->map(fn (string $qid) => ['item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/$qid"]])->values()->all();

        return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);
    });

    $pack = ContentPack::load(ContentPackFixture::DIR.'/valid');
    $pack->checkQids(app(WikidataClient::class));

    expect($pack->errors())->toBe([])
        ->and($pack->warnings())->toBe(['entities.json: "Q900002" (Fixture Player 2) redirects to "Q123" on Wikidata; use "Q123"']);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'sparql') && str_contains((string) $request['query'], '(wd:Q123 wd:Q5)')
        && ! str_contains((string) $request['query'], 'wd:Q900002'));
});

/**
 * The pack's errors for the valid fixture with $change applied to its one Step by Step item.
 *
 * @param  callable(array<string, mixed>): array<string, mixed>  $change
 * @return list<string>
 */
function stepItemErrors(callable $change): array
{
    return packErrors(['step_by_step' => function (array $puzzles) use ($change) {
        $puzzles[0] = $change($puzzles[0]);

        return $puzzles;
    }]);
}

it('fails on a Step by Step item without a difficulty', function (Closure $change) {
    expect(stepItemErrors($change))->toBe(['step_by_step.json: "fixture-club" needs a difficulty']);
})->with([
    'missing' => [fn (array $item) => array_diff_key($item, ['difficulty' => true])],
    'null' => [fn (array $item) => [...$item, 'difficulty' => null]],
]);

it('fails on a Step by Step difficulty outside 1 to 3', function (mixed $difficulty, string $shown) {
    expect(stepItemErrors(fn (array $item) => [...$item, 'difficulty' => $difficulty]))
        ->toBe(["step_by_step.json: \"fixture-club\" difficulty $shown is not 1, 2 or 3"]);
})->with([
    'zero' => [0, '0'],
    'four' => [4, '4'],
    'a text' => ['1', '"1"'],
    'a fraction' => [1.5, '1.5'],
    'a boolean' => [true, 'true'],
]);

it('accepts a Step by Step difficulty of 1, 2 or 3', function (int $difficulty) {
    expect(stepItemErrors(fn (array $item) => [...$item, 'difficulty' => $difficulty]))->toBe([]);
})->with([1, 2, 3]);

it('fails on a Step by Step item without tags', function (Closure $change) {
    expect(stepItemErrors($change))->toBe(['step_by_step.json: "fixture-club" needs tags']);
})->with([
    'missing' => [fn (array $item) => array_diff_key($item, ['tags' => true])],
    'null' => [fn (array $item) => [...$item, 'tags' => null]],
    'empty' => [fn (array $item) => [...$item, 'tags' => []]],
    'a text' => [fn (array $item) => [...$item, 'tags' => 'Q700001']],
    'an object' => [fn (array $item) => [...$item, 'tags' => ['answer' => 'Q700001']]],
]);

it('fails on a Step by Step tag that is not a known QID, a tag list without the answer and a repeated tag', function (array $tags, array $errors) {
    expect(stepItemErrors(fn (array $item) => [...$item, 'tags' => $tags]))->toBe($errors);
})->with([
    'unknown qid' => [['Q700001', 'Q42'], ['step_by_step.json: "fixture-club" uses unknown qid "Q42"']],
    'not a text' => [['Q700001', 5], ['step_by_step.json: "fixture-club" tag 2 needs a qid']],
    'an empty text' => [['', 'Q700001'], ['step_by_step.json: "fixture-club" tag 1 needs a qid']],
    'without the answer' => [['Q800001'], ['step_by_step.json: "fixture-club" tags must include the answer "Q700001"']],
    'a tag three times' => [['Q700001', 'Q800001', 'Q800001', 'Q800001'], ['step_by_step.json: "fixture-club" lists tag "Q800001" twice']],
]);

it('fails on two Step by Step clues that are the same after normalising, and names the first pair', function () {
    $errors = stepItemErrors(function (array $item) {
        $item['steps'][4]['text'] = 'FIXTURE   clue 2!';
        $item['steps'][6]['text'] = 'Fixture clue 3';

        return $item;
    });

    expect($errors)->toBe(['step_by_step.json: "fixture-club" steps 2 and 5 are the same after normalising']);
});

it('fails on a hand-written Step by Step key reserved for generated puzzles', function (string $key) {
    expect(stepItemErrors(fn (array $item) => [...$item, 'key' => $key]))
        ->toBe(["step_by_step.json: \"$key\" uses a key reserved for generated puzzles"]);
})->with(['player-q1', 'club-q700001', 'nation-q142', 'stadium-q12', 'competition-q9']);

it('takes a Step by Step key that only looks like a generated one', function (string $key) {
    expect(stepItemErrors(fn (array $item) => [...$item, 'key' => $key]))->toBe([]);
})->with(['club-q0', 'club-qatar', 'edition-q1', 'player-q1-brother', 'the-player-q1']);
