<?php

use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\LexiconSource;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\LexiconWord;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundPuzzle;
use App\Models\RoundSet;
use Database\Seeders\ContentPackSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\ContentPackFixture;

afterEach(fn () => ContentPackFixture::cleanup());

/**
 * Syncs a copy of the valid fixture pack with $changes applied.
 *
 * @param  array<string, (callable(mixed): mixed)|null>  $changes
 */
function syncFixturePack(array $changes = [], bool $dryRun = false): SyncReport
{
    return app(ContentSync::class)->run(ContentPack::load(ContentPackFixture::make($changes)), $dryRun);
}

// MySQL's JSON type reorders object keys, so stored content and solution are compared with toEqual.

/** The current (newest) seeded puzzle with this key. */
function seededPuzzle(Game $game, string $key): Puzzle
{
    return Puzzle::query()->where('game', $game)->where('source', PuzzleSource::Seed)->where('label', $key)
        ->orderByDesc('id')->firstOrFail();
}

/** Puts the puzzle into a round, which freezes its content and solution. */
function playPuzzle(Puzzle $puzzle): void
{
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => $puzzle->game, 'position' => 1]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $puzzle->id, 'position' => 1]);
}

/**
 * Row counts of every table the sync writes.
 *
 * @return array<string, int>
 */
function contentRowCounts(): array
{
    return collect(['entities', 'entity_aliases', 'people', 'clubs', 'nations', 'puzzles', 'puzzle_entities', 'lexicon_words'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
}

/**
 * Runs $callback and returns the SQL of every insert, update and delete it sent.
 *
 * @return list<string>
 */
function contentWrites(Closure $callback): array
{
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $callback();

    return $writes;
}

/** Answers every Wikidata request with the fixture entities, labelled with their names, all of the right class. */
function fakeWikidata(): void
{
    ContentPackFixture::useScratchCache();
    $names = collect(ContentPack::load(ContentPackFixture::DIR.'/valid')->entities())->pluck('name', 'qid')->all();
    Http::fake(function (Request $request) use ($names) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (str_starts_with($request->url(), 'https://www.wikidata.org/w/api.php')) {
            $entities = [];
            foreach (explode('|', (string) $query['ids']) as $qid) {
                $entities[$qid] = ['id' => $qid, 'lastrevid' => 1, 'labels' => ['en' => ['language' => 'en', 'value' => $names[$qid]]], 'claims' => []];
            }

            return Http::response(['entities' => $entities]);
        }
        preg_match_all('/wd:(Q\d+) wd:Q\d+/', (string) $query['query'], $matches);
        $bindings = collect($matches[1])->unique()
            ->map(fn (string $qid) => ['item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/$qid"]])->values()->all();

        return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);
    });
}

it('creates a missing puzzle, published, with published_at set', function () {
    $this->freezeSecond();
    $report = syncFixturePack();

    $question = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    $connections = seededPuzzle(Game::Connections, 'fixture-player-nation');
    $player = Entity::query()->where('wikidata_qid', 'Q900001')->firstOrFail();
    $nation = Entity::query()->where('wikidata_qid', 'Q800001')->firstOrFail();
    $club = Entity::query()->where('wikidata_qid', 'Q700001')->firstOrFail();

    expect($question->status)->toBe(PuzzleStatus::Published)
        ->and($question->published_at?->equalTo(now()))->toBeTrue()
        ->and($question->content)->toEqual(['question' => 'Which fixture option is right?', 'options' => ['Alpha', 'Beta', 'Gamma', 'Delta']])
        ->and($question->solution)->toBe(['answer_index' => 1])
        ->and($question->toArray())->not->toHaveKey('solution')
        ->and($connections->content)->toEqual(['title' => 'Match the fixture player to his nation'])
        ->and($connections->solution['pairs'][0])->toEqual(['left' => ['text' => 'Fixture Player 1', 'entity_id' => $player->id], 'right' => ['text' => 'Fixture Nation 1', 'entity_id' => $nation->id]])
        ->and(seededPuzzle(Game::StepByStep, 'fixture-club')->solution)->toEqual(['answer' => ['text' => 'Fixture Club', 'entity_id' => $club->id], 'extra_aliases' => ['fixture fc']])
        ->and(seededPuzzle(Game::StepByStep, 'fixture-club')->content['steps'])->toHaveCount(7)
        ->and(seededPuzzle(Game::Associations, 'fixture-association')->content['columns'][2])->toEqual(['key' => 'C', 'clues' => ['C clue 1', 'C clue 2', 'C clue 3', 'C clue 4']])
        ->and(seededPuzzle(Game::Associations, 'fixture-association')->solution['final'])->toEqual(['text' => 'Fixture players', 'accept' => ['fixture men'], 'keyword_groups' => [['fixture'], ['player', 'men']]])
        ->and($player->kind)->toBe(EntityKind::Person)
        ->and($club->aliases()->pluck('alias')->sort()->values()->all())->toBe(['FC Fixture', 'Fixture Club', 'The Fixtures'])
        ->and(Puzzle::query()->where('status', PuzzleStatus::Published)->count())->toBe(5)
        ->and($report->count('entities', SyncReport::CREATED))->toBe(21)
        ->and($report->count('quickfire', SyncReport::CREATED))->toBe(2)
        ->and($report->count('connections', SyncReport::CREATED))->toBe(1)
        ->and($report->count('step_by_step', SyncReport::CREATED))->toBe(1)
        ->and($report->count('associations', SyncReport::CREATED))->toBe(1)
        ->and($report->count('words', SyncReport::CREATED))->toBe(3);
});

it('reports only unchanged rows and writes nothing on a second run with the same pack', function () {
    syncFixturePack();
    $report = null;

    $writes = contentWrites(function () use (&$report) {
        $report = syncFixturePack();
    });

    expect($writes)->toBe([])
        ->and($report->changed())->toBeFalse()
        ->and($report->lines())->toBe([
            'entities: 21 unchanged',
            'quickfire: 2 unchanged',
            'connections: 1 unchanged',
            'step_by_step: 1 unchanged',
            'associations: 1 unchanged',
            'words: 3 unchanged',
        ]);
});

it('updates facts_as_of of a played puzzle in place', function () {
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);

    $report = syncFixturePack(['quickfire' => function (array $items) {
        $items[0]['facts_as_of'] = now()->format('Y-m-d');

        return $items;
    }]);

    $current = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($current->id)->toBe($played->id)
        ->and($current->facts_as_of?->format('Y-m-d'))->toBe(now()->format('Y-m-d'))
        ->and(Puzzle::query()->where('game', Game::Quickfire)->count())->toBe(2)
        ->and($report->count('quickfire', SyncReport::UPDATED))->toBe(1)
        ->and($report->count('quickfire', SyncReport::UNCHANGED))->toBe(1);
});

it('updates the content or solution of an unplayed puzzle in place', function (Closure $change, string $field, mixed $expected) {
    syncFixturePack();
    $before = seededPuzzle(Game::Quickfire, 'fixture-question-one');

    $report = syncFixturePack(['quickfire' => $change]);

    $after = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($after->id)->toBe($before->id)
        ->and($after->status)->toBe(PuzzleStatus::Published)
        ->and($after->{$field})->toEqual($expected)
        ->and(Puzzle::query()->where('game', Game::Quickfire)->count())->toBe(2)
        ->and($report->count('quickfire', SyncReport::UPDATED))->toBe(1);
})->with([
    'content' => [function (array $items) {
        $items[0]['question'] = 'Which fixture option is correct?';

        return $items;
    }, 'content', ['question' => 'Which fixture option is correct?', 'options' => ['Alpha', 'Beta', 'Gamma', 'Delta']]],
    'solution' => [function (array $items) {
        $items[0]['answer'] = 'Gamma';

        return $items;
    }, 'solution', ['answer_index' => 2]],
]);

it('supersedes a played puzzle whose content or solution changed', function (Closure $change, string $field, mixed $expected) {
    $this->freezeSecond();
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);
    $this->travel(1)->minutes();

    $report = syncFixturePack(['quickfire' => $change]);

    $new = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($new->id)->not->toBe($played->id)
        ->and($new->supersedes_id)->toBe($played->id)
        ->and($new->status)->toBe(PuzzleStatus::Published)
        ->and($new->published_at?->equalTo(now()))->toBeTrue()
        ->and($new->{$field})->toEqual($expected)
        ->and($played->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($played->fresh()?->content['question'])->toBe('Which fixture option is right?')
        ->and($report->count('quickfire', SyncReport::SUPERSEDED))->toBe(1);
})->with([
    'content' => [function (array $items) {
        $items[0]['question'] = 'Which fixture option is correct?';

        return $items;
    }, 'content', ['question' => 'Which fixture option is correct?', 'options' => ['Alpha', 'Beta', 'Gamma', 'Delta']]],
    'solution' => [function (array $items) {
        $items[0]['answer'] = 'Gamma';

        return $items;
    }, 'solution', ['answer_index' => 2]],
]);

it('retires a puzzle whose key is removed from the pack and keeps its row', function () {
    syncFixturePack();
    $removed = seededPuzzle(Game::Quickfire, 'fixture-question-two');

    $report = syncFixturePack(['quickfire' => fn (array $items) => [$items[0]]]);

    expect($removed->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and(seededPuzzle(Game::Quickfire, 'fixture-question-one')->status)->toBe(PuzzleStatus::Published)
        ->and($report->count('quickfire', SyncReport::RETIRED))->toBe(1);
});

it('retires the 16 prototype puzzles on a database seeded with them, and leaves other sources alone', function () {
    seedContent();
    $prototype = Puzzle::query()->pluck('id')->all();
    $authored = Puzzle::query()->create([
        'game' => Game::Quickfire, 'source' => PuzzleSource::Authored, 'status' => PuzzleStatus::Published, 'label' => 'hand-written',
        'content' => ['question' => 'Hand written?', 'options' => ['Yes', 'No', 'Maybe', 'Never']], 'solution' => ['answer_index' => 0],
    ]);

    syncFixturePack();

    expect($prototype)->toHaveCount(16)
        ->and(Puzzle::query()->whereIn('id', $prototype)->where('status', PuzzleStatus::Retired)->count())->toBe(16)
        ->and($authored->fresh()?->status)->toBe(PuzzleStatus::Published)
        ->and(Puzzle::query()->where('status', PuzzleStatus::Published)->where('source', PuzzleSource::Seed)->count())->toBe(5);
});

it('matches a puzzle label to its pack key case-sensitively', function () {
    // The prototype's Step by Step puzzle is labelled "Ajax"; MySQL's collation would match it to the key "ajax".
    seedContent();
    $prototype = seededPuzzle(Game::StepByStep, 'Ajax');

    $report = syncFixturePack(['step_by_step' => function (array $puzzles) {
        $puzzles[0]['key'] = 'ajax';

        return $puzzles;
    }]);

    $new = Puzzle::query()->where('game', Game::StepByStep)->where('source', PuzzleSource::Seed)
        ->get()->firstWhere('label', 'ajax');
    expect($prototype->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($prototype->fresh()?->label)->toBe('Ajax')
        ->and($prototype->fresh()?->content)->toEqual($prototype->content)
        ->and($new)->not->toBeNull()
        ->and($new?->id)->not->toBe($prototype->id)
        ->and($new?->supersedes_id)->toBeNull()
        ->and($new?->status)->toBe(PuzzleStatus::Published)
        ->and($report->count('step_by_step', SyncReport::CREATED))->toBe(1)
        ->and($report->count('step_by_step', SyncReport::RETIRED))->toBe(2)
        ->and($report->count('step_by_step', SyncReport::UPDATED))->toBe(0)
        ->and($report->count('step_by_step', SyncReport::SUPERSEDED))->toBe(0);

    // A second run keeps both apart: the new one is unchanged, the old one stays retired.
    $again = syncFixturePack(['step_by_step' => function (array $puzzles) {
        $puzzles[0]['key'] = 'ajax';

        return $puzzles;
    }]);
    expect($again->lines())->toContain('step_by_step: 1 unchanged');
});

it('creates new words with source seed, disables removed ones and keeps their rows', function () {
    syncFixturePack();
    LexiconWord::query()->create(['word' => 'TERMS', 'display' => 'Terms', 'length' => 5, 'source' => LexiconSource::Term]);

    $report = syncFixturePack(['words' => fn (array $words) => ['FIXTURES', 'NET', 'STRIKER']]);

    expect(LexiconWord::query()->where('word', 'STRIKER')->first()?->only(['display', 'length', 'source', 'enabled']))
        ->toBe(['display' => 'STRIKER', 'length' => 7, 'source' => LexiconSource::Seed, 'enabled' => true])
        ->and(LexiconWord::query()->where('word', 'GOALPOST')->first()?->enabled)->toBeFalse()
        ->and(LexiconWord::query()->where('word', 'TERMS')->first()?->enabled)->toBeTrue()
        ->and($report->count('words', SyncReport::CREATED))->toBe(1)
        ->and($report->count('words', SyncReport::DISABLED))->toBe(1)
        ->and($report->count('words', SyncReport::UNCHANGED))->toBe(2);

    $report = syncFixturePack();

    expect(LexiconWord::query()->where('word', 'GOALPOST')->first()?->enabled)->toBeTrue()
        ->and($report->count('words', SyncReport::ENABLED))->toBe(1)
        ->and($report->count('words', SyncReport::DISABLED))->toBe(1);
});

it('leaves no partial writes when the sync fails in the middle', function () {
    // Entities, Quickfire, Connections and Step by Step are written before Associations fails.
    Puzzle::saving(function (Puzzle $puzzle) {
        if ($puzzle->game === Game::Associations) {
            throw new RuntimeException('Associations failed');
        }
    });
    $before = contentRowCounts();

    expect(fn () => syncFixturePack())->toThrow(RuntimeException::class, 'Associations failed')
        ->and(contentRowCounts())->toBe($before)
        ->and($before['entities'])->toBe(0);
});

it('refuses to sync a pack with errors', function () {
    $pack = ContentPack::load(ContentPackFixture::DIR.'/broken');

    expect(fn () => app(ContentSync::class)->run($pack))->toThrow(InvalidArgumentException::class)
        ->and(Puzzle::query()->count())->toBe(0);
});

it('content:sync --dry-run writes nothing and prints the report', function () {
    $dir = ContentPackFixture::make();
    $before = contentRowCounts();

    $this->artisan('content:sync', ['--dry-run' => true, '--path' => $dir])
        ->expectsOutputToContain('Dry run')
        ->expectsOutputToContain('quickfire: 2 created')
        ->expectsOutputToContain('entities: 21 created')
        ->assertSuccessful();

    expect(contentRowCounts())->toBe($before);
});

it('content:sync writes the pack and prints the report', function () {
    $this->artisan('content:sync', ['--path' => ContentPackFixture::make()])
        ->expectsOutputToContain('words: 3 created')
        ->assertSuccessful();

    expect(Puzzle::query()->where('status', PuzzleStatus::Published)->count())->toBe(5);
});

it('content:sync does not read drafts/', function () {
    $draft = json_encode([['key' => 'draft-only-question', 'question' => 'Draft?', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 'A', 'sources' => []]]);
    $dir = ContentPackFixture::make(extra: ['drafts/quickfire.json' => (string) $draft, 'drafts/broken.json' => '{"not": valid json']);

    $this->artisan('content:sync', ['--path' => $dir])->assertSuccessful();

    expect(Puzzle::query()->where('label', 'draft-only-question')->exists())->toBeFalse()
        ->and(Puzzle::query()->where('source', PuzzleSource::Seed)->count())->toBe(5);
});

it('content:sync prints every error of a broken pack, writes nothing and exits non-zero', function () {
    $this->artisan('content:sync', ['--path' => ContentPackFixture::DIR.'/broken'])
        ->expectsOutputToContain('quickfire.json: duplicate key "fixture-question-one"')
        ->expectsOutputToContain('connections.json: "fixture-player-nation" uses unknown qid "Q123456789"')
        ->expectsOutputToContain('words.json: "Hat-trick" is not 2 to 12 letters A to Z')
        ->assertFailed();

    expect(contentRowCounts()['entities'])->toBe(0);
});

it('content:sync prints warnings and still syncs', function () {
    $dir = ContentPackFixture::make(['quickfire' => function (array $items) {
        $items[0]['facts_as_of'] = '2020-01-01';

        return $items;
    }]);

    $this->artisan('content:sync', ['--path' => $dir])
        ->expectsOutputToContain('facts_as_of 2020-01-01 is older than')
        ->assertSuccessful();

    expect(seededPuzzle(Game::Quickfire, 'fixture-question-one')->facts_as_of?->format('Y-m-d'))->toBe('2020-01-01');
});

it('content:sync sends no HTTP request without --check-qids', function () {
    Http::fake();
    config(['content.contact_email' => 'content@example.org']);

    $this->artisan('content:sync', ['--path' => ContentPackFixture::make()])->assertSuccessful();

    Http::assertNothingSent();
});

it('content:sync --check-qids refuses to run and exits non-zero when the contact email is empty', function () {
    Http::fake();
    config(['content.contact_email' => '']);

    $this->artisan('content:sync', ['--check-qids' => true, '--path' => ContentPackFixture::make()])->assertFailed();

    Http::assertNothingSent();
    expect(contentRowCounts()['entities'])->toBe(0);
});

it('content:sync --check-qids sends the configured User-Agent with every Wikidata request', function () {
    config(['content.contact_email' => 'content@example.org', 'content.user_agent' => 'FootyKnowledge/1.0 (content@example.org)']);
    fakeWikidata();

    $this->artisan('content:sync', ['--check-qids' => true, '--path' => ContentPackFixture::make()])->assertSuccessful();

    $recorded = Http::recorded();
    expect($recorded)->not->toBeEmpty()
        ->and($recorded->filter(fn (array $pair) => str_contains($pair[0]->url(), 'query.wikidata.org/sparql')))->not->toBeEmpty();
    foreach ($recorded as [$request]) {
        expect($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0 (content@example.org)']);
    }
});

it('ContentPackSeeder syncs the configured pack and DatabaseSeeder runs it instead of the prototype seeder', function () {
    config(['content.path' => ContentPackFixture::make()]);

    $this->seed(ContentPackSeeder::class);
    expect(Puzzle::query()->where('status', PuzzleStatus::Published)->count())->toBe(5);

    $this->seed();
    expect(Puzzle::query()->count())->toBe(5)
        ->and(EntityAlias::query()->where('alias', 'Zinedine Zidane')->exists())->toBeFalse();
});
