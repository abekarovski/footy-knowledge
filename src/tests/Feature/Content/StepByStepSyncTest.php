<?php

use App\Content\Generation\StepByStepFile;
use App\Content\Generation\StepByStepSync;
use App\Content\SyncReport;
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
use Database\Seeders\ContentPackSeeder;
use Database\Seeders\StepByStepGeneratedSeeder;
use Illuminate\Console\ManuallyFailedException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// The sync of the generated Step by Step puzzles (source generated), and the seeder db:seed runs it with.

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/footy-sbs-sync-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
    ContentPackFixture::cleanup();
    CatalogueFixture::cleanup();
});

/** A rule of FirstClueCounter::RULES that counts each kind. */
const SBS_SYNC_RULES = ['player' => 'shirt', 'club' => 'founded', 'nation' => 'host', 'stadium' => 'opened', 'competition' => 'winner'];

/**
 * An item of the generated file.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function sbsSyncItem(string $kind = 'player', string $qid = 'Q900001', string $name = 'Fixture Player 1', array $changes = []): array
{
    return [...[
        'key' => $kind.'-'.mb_strtolower($qid),
        'kind' => $kind,
        'answer' => $qid,
        'name' => $name,
        'extra_aliases' => ['Extra'],
        'difficulty' => 2,
        'tags' => [$qid],
        'first' => ['match' => ['rule' => SBS_SYNC_RULES[$kind], 'year' => 1900], 'candidates' => 2],
        'steps' => array_map(fn (int $i) => [
            'type' => "type$i",
            'rank' => $i,
            'fact' => "fact:$i",
            'keys' => ['entity:Q'.(5000 + $i)],
            'text' => "Generated clue $i about $qid",
            'sources' => [['url' => "https://www.wikidata.org/wiki/$qid", 'note' => "Wikidata P569: $qid"]],
        ], range(1, 7)),
    ], ...$changes];
}

/**
 * The two items most tests sync: a player tagged with himself, a nation and a club, and the club.
 *
 * @return list<array<string, mixed>>
 */
function sbsSyncItems(): array
{
    return [
        sbsSyncItem(changes: ['tags' => ['Q700001', 'Q800001', 'Q900001']]),
        sbsSyncItem('club', 'Q700001', 'Fixture Club', ['difficulty' => 3]),
    ];
}

/**
 * A directory holding the generated file with these items.
 *
 * @param  list<array<string, mixed>>  $items
 */
function sbsSyncDir(array $items): string
{
    $dir = sys_get_temp_dir().'/footy-sbs-sync-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($dir);
    File::put($dir.'/'.StepByStepFile::FILE, StepByStepFile::encode($items));

    return $dir;
}

/**
 * Syncs a generated file with these items.
 *
 * @param  list<array<string, mixed>>  $items
 */
function sbsSyncRun(array $items, bool $dryRun = false): SyncReport
{
    return app(StepByStepSync::class)->run(StepByStepFile::load(sbsSyncDir($items)), $dryRun);
}

/** Seeds the valid fixture pack: the entities the items name, and its own puzzles (source seed). */
function sbsSyncPack(): void
{
    config(['content.path' => ContentPackFixture::make()]);
    test()->seed(ContentPackSeeder::class);
}

function sbsSyncEntity(string $qid): int
{
    return Entity::query()->where('wikidata_qid', $qid)->valueOrFail('id');
}

/**
 * The ids of the entities with these QIDs, ascending.
 *
 * @param  list<string>  $qids
 * @return list<int>
 */
function sbsSyncEntities(array $qids): array
{
    $ids = array_map(sbsSyncEntity(...), $qids);
    sort($ids);

    return $ids;
}

/** The current (newest) generated puzzle with this key. */
function sbsSyncPuzzle(string $key): Puzzle
{
    return Puzzle::query()->where('game', Game::StepByStep)->where('source', PuzzleSource::Generated)->where('label', $key)
        ->orderByDesc('id')->firstOrFail();
}

/** Puts the puzzle into a round, which freezes its content and solution. */
function sbsSyncPlay(Puzzle $puzzle): void
{
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => $puzzle->game, 'position' => 1]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $puzzle->id, 'position' => 1]);
}

/**
 * The entity ids of the puzzle's rows of one role in puzzle_entities, ascending.
 *
 * @return list<int>
 */
function sbsSyncLinks(Puzzle $puzzle, PuzzleEntityRole $role): array
{
    return PuzzleEntity::query()->where('puzzle_id', $puzzle->id)->where('role', $role)->orderBy('entity_id')->pluck('entity_id')->all();
}

/**
 * Every puzzle, link and scope row, to tell that nothing was written.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function sbsSyncRows(): array
{
    return collect(['puzzles' => 'id', 'puzzle_entities' => 'id', 'puzzle_scopes' => 'puzzle_id'])
        ->map(fn (string $key, string $table) => DB::table($table)->orderBy($key)->get()->map(fn (object $row) => (array) $row)->all())
        ->all();
}

it('creates published generated puzzles with their difficulty, tags and a tag row per tag', function () {
    sbsSyncPack();
    $this->freezeSecond();

    $report = sbsSyncRun(sbsSyncItems());

    $player = sbsSyncPuzzle('player-q900001');
    $tags = ['Q700001', 'Q800001', 'Q900001'];
    expect($report->lines())->toBe(['step_by_step_generated: 2 created'])
        ->and($player->status)->toBe(PuzzleStatus::Published)
        ->and($player->published_at?->equalTo(now()))->toBeTrue()
        ->and($player->facts_as_of)->toBeNull()
        ->and($player->context_id)->toBeNull()
        ->and($player->difficulty)->toBe(2)
        ->and($player->tags)->toBe($tags)
        ->and($player->content)->toEqual(['steps' => array_column(sbsSyncItems()[0]['steps'], 'text')])
        ->and($player->solution)->toEqual(['answer' => ['text' => 'Fixture Player 1', 'entity_id' => sbsSyncEntity('Q900001')], 'extra_aliases' => ['Extra']])
        ->and(sbsSyncLinks($player, PuzzleEntityRole::Tag))->toBe(sbsSyncEntities($tags))
        ->and(sbsSyncLinks($player, PuzzleEntityRole::Answer))->toBe([sbsSyncEntity('Q900001')])
        ->and(sbsSyncPuzzle('club-q700001')->difficulty)->toBe(3)
        ->and(sbsSyncLinks(sbsSyncPuzzle('club-q700001'), PuzzleEntityRole::Tag))->toBe([sbsSyncEntity('Q700001')]);
});

it('stores neither the keys nor the first clue of an item, so no answer data reaches a player before the reveal', function () {
    sbsSyncPack();
    sbsSyncRun(sbsSyncItems());

    $player = sbsSyncPuzzle('player-q900001');

    expect(array_keys($player->content))->toBe(['steps'])
        ->and(array_keys($player->solution))->toBe(['answer', 'extra_aliases'])
        ->and(DB::table('puzzles')->where('id', $player->id)->get()->map(fn (object $row) => json_encode($row))->implode(''))
        ->not->toContain('entity:Q5001')->not->toContain('candidates')->not->toContain('"rule"')
        // The answer and the other hidden fields stay out of the serialised puzzle.
        ->and(array_keys($player->toArray()))->not->toContain('solution', 'first', 'keys', 'difficulty', 'tags');
});

it('reports a changed first clue or changed keys as unchanged and writes nothing, as neither is stored', function () {
    sbsSyncPack();
    sbsSyncRun(sbsSyncItems());
    $before = sbsSyncRows();
    [$player, $club] = sbsSyncItems();
    $player['first']['candidates'] = 4;
    $player['steps'][2]['keys'] = ['edition:Q77'];
    $club['steps'][0]['fact'] = 'founded';

    $report = sbsSyncRun([$player, $club]);

    expect($report->lines())->toBe(['step_by_step_generated: 2 unchanged'])
        ->and(sbsSyncRows())->toBe($before);
});

it('reports everything unchanged on a second run and writes nothing', function () {
    sbsSyncPack();
    sbsSyncRun(sbsSyncItems());
    sbsSyncPlay(sbsSyncPuzzle('club-q700001'));
    $before = sbsSyncRows();
    $this->travel(5)->minutes();

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $report = sbsSyncRun(sbsSyncItems());

    expect($report->lines())->toBe(['step_by_step_generated: 2 unchanged'])
        ->and($report->changed())->toBeFalse()
        ->and($writes)->toBe([])
        ->and(sbsSyncRows())->toBe($before);
});

it('updates a changed difficulty and changed tags of a played puzzle in place', function (array $changes) {
    sbsSyncPack();
    sbsSyncRun(sbsSyncItems());
    $played = sbsSyncPuzzle('player-q900001');
    sbsSyncPlay($played);
    [$player, $club] = sbsSyncItems();

    $report = sbsSyncRun([[...$player, ...$changes], $club]);

    $now = sbsSyncPuzzle('player-q900001');
    expect($report->lines())->toBe(['step_by_step_generated: 1 updated, 1 unchanged'])
        ->and($now->id)->toBe($played->id)
        ->and($now->status)->toBe(PuzzleStatus::Published)
        ->and($now->difficulty)->toBe($changes['difficulty'] ?? 2)
        ->and($now->tags)->toBe($changes['tags'] ?? $player['tags'])
        ->and(sbsSyncLinks($now, PuzzleEntityRole::Tag))->toBe(sbsSyncEntities($now->tags ?? []));
})->with([
    'the difficulty' => [['difficulty' => 1]],
    'the tags' => [['tags' => ['Q800001', 'Q900001']]],
]);

it('supersedes a played puzzle with a changed step under the same label', function () {
    sbsSyncPack();
    sbsSyncRun(sbsSyncItems());
    $played = sbsSyncPuzzle('player-q900001');
    sbsSyncPlay($played);
    [$player, $club] = sbsSyncItems();
    $player['steps'][3]['text'] = 'Another fourth clue';

    $report = sbsSyncRun([$player, $club]);

    $new = sbsSyncPuzzle('player-q900001');
    expect($report->lines())->toBe(['step_by_step_generated: 1 superseded, 1 unchanged'])
        ->and($new->id)->not->toBe($played->id)
        ->and($new->supersedes_id)->toBe($played->id)
        ->and($new->source)->toBe(PuzzleSource::Generated)
        ->and($new->status)->toBe(PuzzleStatus::Published)
        ->and($new->difficulty)->toBe(2)
        ->and($new->tags)->toBe($played->tags)
        ->and($new->content['steps'][3])->toBe('Another fourth clue')
        ->and($played->refresh()->status)->toBe(PuzzleStatus::Retired)
        ->and($played->content['steps'][3])->toBe('Generated clue 4 about Q900001')
        // The next run finds the new row and leaves both alone.
        ->and(sbsSyncRun([$player, $club])->lines())->toBe(['step_by_step_generated: 2 unchanged']);
});

it('changes an unplayed puzzle in place when a step, an alias or the name of its answer changes', function (Closure $change) {
    sbsSyncPack();
    sbsSyncRun(sbsSyncItems());
    $id = sbsSyncPuzzle('player-q900001')->id;
    [$player, $club] = sbsSyncItems();

    $report = sbsSyncRun([$change($player), $club]);

    expect($report->lines())->toBe(['step_by_step_generated: 1 updated, 1 unchanged'])
        ->and(sbsSyncPuzzle('player-q900001')->id)->toBe($id)
        ->and(Puzzle::query()->where('source', PuzzleSource::Generated)->count())->toBe(2);
})->with([
    'a step' => [fn (array $item) => array_replace_recursive($item, ['steps' => [0 => ['text' => 'Another first clue']]])],
    'the extra aliases' => [fn (array $item) => [...$item, 'extra_aliases' => ['Other']]],
]);

it('retires a generated puzzle that left the file and publishes it again when it returns', function () {
    sbsSyncPack();
    sbsSyncRun(sbsSyncItems());
    [$player, $club] = sbsSyncItems();
    $id = sbsSyncPuzzle('club-q700001')->id;

    $report = sbsSyncRun([$player]);

    expect($report->lines())->toBe(['step_by_step_generated: 1 retired, 1 unchanged'])
        ->and(sbsSyncPuzzle('club-q700001')->status)->toBe(PuzzleStatus::Retired)
        ->and(sbsSyncPuzzle('player-q900001')->status)->toBe(PuzzleStatus::Published)
        ->and(sbsSyncRun([$player])->lines())->toBe(['step_by_step_generated: 1 unchanged'])
        ->and(sbsSyncRun([$player, $club])->lines())->toBe(['step_by_step_generated: 1 updated, 1 unchanged'])
        ->and(sbsSyncPuzzle('club-q700001')->id)->toBe($id)
        ->and(sbsSyncPuzzle('club-q700001')->status)->toBe(PuzzleStatus::Published);
});

it('never touches the pack puzzles or the generated puzzles of another game', function () {
    sbsSyncPack();
    $connections = Puzzle::query()->where('game', Game::Connections)->orderBy('id')->firstOrFail()->replicate();
    $connections->fill(['source' => PuzzleSource::Generated, 'label' => 'generated-connections'])->save();
    sbsSyncRun(sbsSyncItems());
    $others = fn () => DB::table('puzzles')->where(fn ($q) => $q->where('source', '!=', PuzzleSource::Generated->value)->orWhere('game', '!=', Game::StepByStep->value))
        ->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
    $before = $others();
    $this->travel(5)->minutes();

    $report = sbsSyncRun([]);

    expect($report->lines())->toBe(['step_by_step_generated: 2 retired'])
        ->and($others())->toBe($before)
        ->and(Puzzle::query()->where('game', Game::StepByStep)->where('source', PuzzleSource::Seed)->where('status', PuzzleStatus::Published)->count())->toBe(1)
        ->and($connections->refresh()->status)->toBe(PuzzleStatus::Published);
});

it('writes nothing on a dry run and reports what a run would do', function () {
    sbsSyncPack();
    $empty = sbsSyncRows();

    expect(sbsSyncRun(sbsSyncItems(), true)->lines())->toBe(['step_by_step_generated: 2 created'])
        ->and(sbsSyncRows())->toBe($empty);

    sbsSyncRun(sbsSyncItems());
    $synced = sbsSyncRows();
    [$player] = sbsSyncItems();

    expect(sbsSyncRun([[...$player, 'difficulty' => 1]], true)->lines())->toBe(['step_by_step_generated: 1 updated, 1 retired'])
        ->and(sbsSyncRows())->toBe($synced);
});

it('leaves no partial writes when the sync fails in the middle', function () {
    sbsSyncPack();
    $before = sbsSyncRows();
    Puzzle::saving(function (Puzzle $puzzle) {
        if ($puzzle->label === 'club-q700001') {
            throw new RuntimeException('The club failed');
        }
    });

    expect(fn () => sbsSyncRun(sbsSyncItems()))->toThrow(RuntimeException::class, 'The club failed')
        ->and(sbsSyncRows())->toBe($before);
});

it('refuses a file with errors, of its shape or against the database, before writing anything', function (array $changes, string $error) {
    sbsSyncPack();
    $before = sbsSyncRows();
    [$player, $club] = sbsSyncItems();

    expect(fn () => sbsSyncRun([$player, [...$club, ...$changes]]))->toThrow(InvalidArgumentException::class, $error)
        ->and(sbsSyncRows())->toBe($before);
})->with([
    'a shape error' => [['difficulty' => 4], 'step-by-step-generated.json: "club-q700001" difficulty 4 is not 1, 2 or 3'],
    'an unknown tag' => [['tags' => ['Q700001', 'Q123456']], 'step-by-step-generated.json: "club-q700001" tag "Q123456" is not in the catalogue'],
]);

it('StepByStepGeneratedSeeder syncs the configured file and prints its report', function () {
    sbsSyncPack();
    config(['content.generated_path' => sbsSyncDir(sbsSyncItems())]);

    $this->artisan('db:seed', ['--class' => StepByStepGeneratedSeeder::class, '--force' => true])
        ->expectsOutputToContain('step_by_step_generated: 2 created')
        ->assertSuccessful();
    $this->artisan('db:seed', ['--class' => StepByStepGeneratedSeeder::class, '--force' => true])
        ->expectsOutputToContain('step_by_step_generated: 2 unchanged')
        ->assertSuccessful();
});

it('StepByStepGeneratedSeeder fails with every error of the file and writes nothing', function (array $changes, array $errors) {
    sbsSyncPack();
    [$player, $club] = sbsSyncItems();
    $dir = sbsSyncDir([$player, [...$club, ...$changes]]);
    config(['content.generated_path' => $dir]);
    $before = sbsSyncRows();

    expect(fn () => app(StepByStepGeneratedSeeder::class)->run())->toThrow(
        ManuallyFailedException::class,
        'The generated puzzles in '.$dir.' have '.count($errors)." error(s); nothing was written:\n".implode("\n", $errors),
    );

    expect(Artisan::call('db:seed', ['--class' => StepByStepGeneratedSeeder::class, '--force' => true]))->toBe(1)
        ->and(sbsSyncRows())->toBe($before);
})->with([
    'shape errors, the database not asked' => [
        ['difficulty' => 4, 'tags' => ['Q700001', 'Q123456', 'x']],
        [
            'step-by-step-generated.json: "club-q700001" difficulty 4 is not 1, 2 or 3',
            'step-by-step-generated.json: "club-q700001" tag 3 is not a QID',
        ],
    ],
    'database errors' => [
        ['name' => 'Another Club', 'tags' => ['Q700001', 'Q123456']],
        [
            'step-by-step-generated.json: "club-q700001" name "Another Club" is not the stored name "Fixture Club" of Q700001',
            'step-by-step-generated.json: "club-q700001" tag "Q123456" is not in the catalogue',
        ],
    ],
]);

it('db:seed syncs the generated puzzles after the pack and the catalogue, before the scopes', function () {
    // Q990302 is in the fixture catalogue snapshot only, so the sync has to run after CatalogueSeeder. The content pack
    // is the live one's hand-written files: nothing here reads its generated items.
    config([
        'content.path' => ContentPackFixture::liveWithoutGenerated(),
        'content.catalogue_path' => CatalogueFixture::make(),
        'content.generated_path' => sbsSyncDir([sbsSyncItem('player', 'Q990302', 'Fixture Striker')]),
    ]);

    $exit = Artisan::call('db:seed', ['--force' => true]);
    $output = Artisan::output();
    preg_match_all('/Database\\\\Seeders\\\\(\w+) \.+ RUNNING/', $output, $seeders);

    expect($exit)->toBe(0)
        ->and($seeders[1])->toBe(['ContentPackSeeder', 'CatalogueSeeder', 'ConnectionsGeneratorSeeder', 'LexiconSeeder', 'StepByStepGeneratedSeeder', 'ScopeSeeder'])
        ->and($output)->toContain('step_by_step_generated: 1 created')
        ->and(sbsSyncPuzzle('player-q990302')->status)->toBe(PuzzleStatus::Published);
});
