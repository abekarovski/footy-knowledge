<?php

use App\Catalogue\EntityWriter;
use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleEntityRole;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\PuzzleEntity;
use App\Models\Round;
use App\Models\RoundPuzzle;
use App\Models\RoundSet;
use Database\Seeders\GeneratedContentSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// The sync of associations-generated.json (ContentSync::runGenerated()): puzzles of source generated, built on
// entities the catalogue stores.

afterEach(function () {
    ContentPackFixture::cleanup();
    CatalogueFixture::cleanup();
});

/**
 * A generated item: the answers are players $players, the tags the answers and the club Q7156.
 *
 * @param  list<string>  $players  4 QIDs
 * @return array<string, mixed>
 */
function generatedSyncItem(string $key, array $players = ['Q615', 'Q1835', 'Q17499', 'Q20110']): array
{
    $columns = [];
    foreach ($players as $i => $qid) {
        $columns[] = [
            'answer' => $qid,
            'name' => "Shown $qid",
            'clues' => ["$key $i one", "$key $i two", "$key $i three", "$key $i four"],
            'extra_aliases' => ["Short $qid"],
            'sources' => [['url' => "https://www.wikidata.org/wiki/$qid", 'note' => 'catalogue people.nation_id']],
        ];
    }

    return [
        'key' => $key,
        'difficulty' => 2,
        'tags' => [...$players, 'Q7156'],
        'columns' => $columns,
        'final' => ['text' => 'Shown Club', 'accept' => ['The Shown'], 'keyword_groups' => [[' shown club ']]],
        'facts_as_of' => '2026-12-01',
    ];
}

/** The catalogue entities generatedSyncItem() names by default. */
function generatedSyncEntities(): void
{
    $writer = app(EntityWriter::class);
    foreach (['Q615', 'Q1835', 'Q17499', 'Q20110'] as $qid) {
        $writer->syncCatalogue(EntityKind::Person, $qid, "Player $qid", [], false, 40);
    }
    $writer->syncCatalogue(EntityKind::Club, 'Q7156', 'Club Q7156', [], false, 40);
}

/**
 * A copy of the valid fixture pack with $items as associations-generated.json.
 *
 * @param  list<array<string, mixed>>  $items
 */
function generatedSyncDir(array $items): string
{
    return ContentPackFixture::make([], ['associations-generated.json' => json_encode($items, JSON_THROW_ON_ERROR)]);
}

/**
 * @param  list<array<string, mixed>>  $items
 */
function generatedSync(array $items, bool $dryRun = false): SyncReport
{
    return app(ContentSync::class)->runGenerated(ContentPack::load(generatedSyncDir($items)), $dryRun);
}

/** The current (newest) generated puzzle with this key. */
function generatedPuzzle(string $key): Puzzle
{
    return Puzzle::query()->where('game', Game::Associations)->where('source', PuzzleSource::Generated)->where('label', $key)
        ->orderByDesc('id')->firstOrFail();
}

function generatedSyncId(string $qid): int
{
    return Entity::query()->where('wikidata_qid', $qid)->valueOrFail('id');
}

/**
 * @return list<int> the entity ids of the puzzle's puzzle_entities rows of a role, sorted
 */
function generatedSyncLinks(Puzzle $puzzle, PuzzleEntityRole $role): array
{
    return PuzzleEntity::query()->where('puzzle_id', $puzzle->id)->where('role', $role)->orderBy('entity_id')->pluck('entity_id')->all();
}

/** Puts the puzzle into a round, which freezes its content and solution. */
function generatedSyncPlay(Puzzle $puzzle): void
{
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => $puzzle->game, 'position' => 1]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $puzzle->id, 'position' => 1]);
}

/**
 * @return list<string> the SQL of every insert, update and delete $callback sent
 */
function generatedSyncWrites(Closure $callback): array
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

it('creates published generated puzzles with the column names, entity ids, difficulty and tag rows', function () {
    generatedSyncEntities();
    $report = generatedSync([generatedSyncItem('club-one'), generatedSyncItem('club-two')]);

    $puzzle = generatedPuzzle('club-one');
    $ids = array_map(generatedSyncId(...), ['Q615', 'Q1835', 'Q17499', 'Q20110', 'Q7156']);
    $answers = array_slice($ids, 0, 4);
    sort($answers);
    $tags = $ids;
    sort($tags);

    expect($report->lines())->toBe(['associations-generated: 2 created'])
        ->and($puzzle->status)->toBe(PuzzleStatus::Published)
        ->and($puzzle->published_at)->not->toBeNull()
        ->and($puzzle->label)->toBe('club-one')
        ->and($puzzle->difficulty)->toBe(2)
        ->and($puzzle->context_id)->toBeNull()
        ->and($puzzle->facts_as_of?->format('Y-m-d'))->toBe('2026-12-01')
        ->and($puzzle->tags)->toBe(['Q615', 'Q1835', 'Q17499', 'Q20110', 'Q7156'])
        ->and($puzzle->content['columns'][1])->toEqual(['key' => 'B', 'clues' => ['club-one 1 one', 'club-one 1 two', 'club-one 1 three', 'club-one 1 four']])
        ->and($puzzle->solution['columns'][1])->toEqual(['key' => 'B', 'answer' => ['text' => 'Shown Q1835', 'entity_id' => generatedSyncId('Q1835')], 'extra_aliases' => ['Short Q1835']])
        ->and($puzzle->solution['final'])->toEqual(['text' => 'Shown Club', 'accept' => ['The Shown'], 'keyword_groups' => [[' shown club ']]])
        ->and(generatedSyncLinks($puzzle, PuzzleEntityRole::Answer))->toBe($answers)
        ->and(generatedSyncLinks($puzzle, PuzzleEntityRole::Tag))->toBe($tags)
        // The catalogue keeps its own names: the column name is the answer's text only.
        ->and(Entity::query()->where('wikidata_qid', 'Q1835')->value('name'))->toBe('Player Q1835');
});

it('reports only unchanged and writes nothing on a second run with the same file', function () {
    generatedSyncEntities();
    $items = [generatedSyncItem('club-one'), generatedSyncItem('club-two')];
    generatedSync($items);

    $report = null;
    $writes = generatedSyncWrites(function () use ($items, &$report) {
        $report = generatedSync($items);
    });

    expect($writes)->toBe([])
        ->and($report->lines())->toBe(['associations-generated: 2 unchanged'])
        ->and($report->changed())->toBeFalse();
});

it('locks and reads the stored generated puzzles in one query, however many items the file has', function () {
    generatedSyncEntities();
    $items = [generatedSyncItem('club-one'), generatedSyncItem('club-two'), generatedSyncItem('club-three')];
    generatedSync($items);

    // One locking read for the whole file, not one per item of a file that holds hundreds.
    $reads = [];
    DB::listen(function ($query) use (&$reads) {
        if (preg_match('/^select .*from `puzzles`.* for update$/is', $query->sql) === 1) {
            $reads[] = $query->sql;
        }
    });
    $report = generatedSync($items);

    expect($reads)->toHaveCount(1)
        ->and($report->lines())->toBe(['associations-generated: 3 unchanged']);
});

it('skips an item with a QID that is not stored and syncs the others', function () {
    generatedSyncEntities();

    $report = generatedSync([
        generatedSyncItem('club-missing-answer', ['Q615', 'Q1835', 'Q17499', 'Q999999999']),
        [...generatedSyncItem('club-missing-tag'), 'tags' => ['Q615', 'Q999999998']],
        generatedSyncItem('club-one'),
    ]);

    expect($report->lines())->toBe(['associations-generated: 1 created, 2 skipped'])
        ->and(Puzzle::query()->where('source', PuzzleSource::Generated)->pluck('label')->all())->toBe(['club-one']);
});

it('leaves the puzzle of a skipped item as it is', function () {
    generatedSyncEntities();
    generatedSync([generatedSyncItem('club-one')]);
    $before = generatedPuzzle('club-one');

    $report = generatedSync([generatedSyncItem('club-one', ['Q615', 'Q1835', 'Q17499', 'Q999999999'])]);

    expect($report->lines())->toBe(['associations-generated: 1 skipped'])
        ->and($report->changed())->toBeFalse()
        ->and(generatedPuzzle('club-one')->getAttributes())->toBe($before->getAttributes());
});

it('retires the generated puzzle of an item that left the file, and no puzzle of another source', function () {
    generatedSyncEntities();
    app(ContentSync::class)->run(ContentPack::load(ContentPackFixture::DIR.'/valid'));
    generatedSync([generatedSyncItem('club-one'), generatedSyncItem('club-two')]);

    $report = generatedSync([generatedSyncItem('club-two')]);

    expect($report->lines())->toBe(['associations-generated: 1 retired, 1 unchanged'])
        ->and(generatedPuzzle('club-one')->status)->toBe(PuzzleStatus::Retired)
        ->and(generatedPuzzle('club-two')->status)->toBe(PuzzleStatus::Published)
        ->and(Puzzle::query()->where('source', PuzzleSource::Seed)->where('status', PuzzleStatus::Published)->count())->toBe(14);

    // The hand-written sync in turn leaves the generated ones alone.
    app(ContentSync::class)->run(ContentPack::load(ContentPackFixture::DIR.'/valid'));

    expect(generatedPuzzle('club-two')->status)->toBe(PuzzleStatus::Published);
});

it('retires nothing when there is no generated file', function () {
    generatedSyncEntities();
    generatedSync([generatedSyncItem('club-one')]);

    $report = app(ContentSync::class)->runGenerated(ContentPack::load(ContentPackFixture::DIR.'/valid'));

    expect($report->lines())->toBe(['associations-generated: nothing'])
        ->and(generatedPuzzle('club-one')->status)->toBe(PuzzleStatus::Published);
});

it('changes difficulty and tags of a played generated puzzle in place', function (array $change) {
    generatedSyncEntities();
    generatedSync([generatedSyncItem('club-one')]);
    $played = generatedPuzzle('club-one');
    generatedSyncPlay($played);

    $report = generatedSync([[...generatedSyncItem('club-one'), ...$change]]);

    $current = generatedPuzzle('club-one');
    $tags = $change['tags'] ?? generatedSyncItem('club-one')['tags'];
    expect($report->lines())->toBe(['associations-generated: 1 updated'])
        ->and($current->id)->toBe($played->id)
        ->and($current->difficulty)->toBe($change['difficulty'] ?? 2)
        ->and($current->tags)->toBe($tags)
        ->and(generatedSyncLinks($current, PuzzleEntityRole::Tag))->toBe(collect($tags)->map(generatedSyncId(...))->sort()->values()->all());
})->with([
    'difficulty' => [['difficulty' => 3]],
    'tags' => [['tags' => ['Q615', 'Q7156']]],
]);

it('supersedes a played generated puzzle whose clue changed, with a new generated row', function () {
    generatedSyncEntities();
    generatedSync([generatedSyncItem('club-one')]);
    $played = generatedPuzzle('club-one');
    generatedSyncPlay($played);
    $changed = generatedSyncItem('club-one');
    $changed['columns'][2]['clues'][3] = 'another clue';

    $report = generatedSync([$changed]);

    $new = generatedPuzzle('club-one');
    expect($report->lines())->toBe(['associations-generated: 1 superseded'])
        ->and($new->id)->not->toBe($played->id)
        ->and($new->source)->toBe(PuzzleSource::Generated)
        ->and($new->supersedes_id)->toBe($played->id)
        ->and($new->status)->toBe(PuzzleStatus::Published)
        ->and($played->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and(Puzzle::query()->where('source', PuzzleSource::Generated)->count())->toBe(2);
});

it('writes nothing on a dry run', function () {
    generatedSyncEntities();
    generatedSync([generatedSyncItem('club-one')]);
    $rows = fn () => [DB::table('puzzles')->orderBy('id')->get()->all(), DB::table('puzzle_entities')->orderBy('id')->get()->all()];
    $before = $rows();

    $report = generatedSync([generatedSyncItem('club-two')], true);

    expect($report->lines())->toBe(['associations-generated: 1 created, 1 retired'])
        ->and($rows())->toEqual($before);
});

it('refuses a pack with errors', function () {
    generatedSyncEntities();

    expect(fn () => generatedSync([[...generatedSyncItem('club-one'), 'difficulty' => 9]]))->toThrow(InvalidArgumentException::class)
        ->and(Puzzle::query()->count())->toBe(0);
});

it('content:sync prints the generated section after the hand-written ones, on a dry run too', function () {
    generatedSyncEntities();
    $dir = generatedSyncDir([generatedSyncItem('club-one'), generatedSyncItem('club-two')]);

    $this->artisan('content:sync', ['--path' => $dir, '--dry-run' => true])
        ->expectsOutputToContain('associations-generated: 2 created')
        ->assertSuccessful();
    expect(Puzzle::query()->count())->toBe(0);

    $this->artisan('content:sync', ['--path' => $dir])
        ->expectsOutputToContain('associations-generated: 2 created')
        ->assertSuccessful();
    expect(Puzzle::query()->where('source', PuzzleSource::Generated)->where('status', PuzzleStatus::Published)->count())->toBe(2);
});

it('content:sync prints no generated section without a generated file', function () {
    $this->artisan('content:sync', ['--path' => ContentPackFixture::make()])
        ->doesntExpectOutputToContain('associations-generated')
        ->assertSuccessful();
});

it('db:seed publishes a generated item whose entities only the catalogue snapshot creates', function () {
    config(['content.path' => generatedSyncDir([generatedSyncItem('club-one')]), 'content.catalogue_path' => CatalogueFixture::make()]);

    $this->seed();

    $puzzle = generatedPuzzle('club-one');
    expect($puzzle->status)->toBe(PuzzleStatus::Published)
        ->and($puzzle->solution['columns'][0]['answer'])->toEqual(['text' => 'Shown Q615', 'entity_id' => generatedSyncId('Q615')]);
});

it('GeneratedContentSeeder does nothing without a generated file', function () {
    config(['content.path' => ContentPackFixture::make()]);

    $writes = generatedSyncWrites(fn () => $this->seed(GeneratedContentSeeder::class));

    expect($writes)->toBe([]);
});
