<?php

use App\Catalogue\JsonLines;
use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleEntityRole;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\ScopeKind;
use App\Models\Entity;
use App\Models\LexiconWord;
use App\Models\Puzzle;
use App\Models\PuzzleEntity;
use App\Models\Scope;
use App\Support\TextNormalizer;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

// The live content pack (config content.path, database/content): what db:seed syncs on every deploy.

/**
 * A live pack file, decoded on its own (not through ContentPack), so the counts below don't depend on the code
 * they check.
 *
 * @return list<mixed>
 */
function livePackFile(string $name): array
{
    return json_decode((string) file_get_contents(config('content.path')."/$name.json"), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The items of a pack section, decoded on their own: Quickfire has two files, the hand-written one and the generated
 * one.
 *
 * @return list<mixed>
 */
function livePackItems(string $section): array
{
    return $section === 'quickfire'
        ? [...livePackFile('quickfire'), ...livePackFile('quickfire-generated')]
        : livePackFile($section);
}

/** Pack file of each puzzle game. */
const LIVE_PACK_GAMES = [
    'quickfire' => Game::Quickfire,
    'connections' => Game::Connections,
    'step_by_step' => Game::StepByStep,
    'associations' => Game::Associations,
];

/** Hosts of the derived group, one source between them: a hand-written Quickfire item needs a source outside them. */
const LIVE_DERIVED_HOSTS = ['wikidata.org', 'wikipedia.org', 'github.com', 'raw.githubusercontent.com'];

/** No hand-written Quickfire item cites a host that holds one of these. */
const LIVE_BANNED_HOSTS = [
    'fbref', 'rsssf', 'worldfootball', 'transfermarkt', 'statsbomb', 'hudl', 'sportmonks', 'football-data', 'engsoccerdata',
];

/** The snapshot files of database/catalogue that hold entities, so a Quickfire tag may name one of theirs. */
const LIVE_SNAPSHOT_ENTITY_FILES = ['nations', 'stadiums', 'clubs', 'national_teams', 'competitions', 'editions', 'people'];

it('validates with zero errors', function () {
    $pack = ContentPack::load(config('content.path'));

    expect(config('content.path'))->toBe(database_path('content'))
        ->and($pack->errors())->toBe([])
        ->and($pack->quickfire())->toHaveCount(count(livePackItems('quickfire')))
        ->and($pack->words())->toHaveCount(count(livePackFile('words')));
});

it('syncs into an empty database: one published puzzle per pack item and every pack word enabled', function () {
    expect(Puzzle::query()->count())->toBe(0)
        ->and(LexiconWord::query()->count())->toBe(0);

    $report = app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    foreach (LIVE_PACK_GAMES as $file => $game) {
        $keys = array_column(livePackItems($file), 'key');
        $published = Puzzle::query()->where('game', $game)->where('status', PuzzleStatus::Published);

        expect($keys)->not->toBeEmpty()
            ->and((clone $published)->count())->toBe(count($keys), "published $file puzzles")
            ->and((clone $published)->where('source', PuzzleSource::Seed)->pluck('label')->sort()->values()->all())
            ->toBe(collect($keys)->sort()->values()->all())
            ->and($report->count($file, SyncReport::CREATED))->toBe(count($keys));
    }

    $words = livePackFile('words');
    expect(LexiconWord::query()->where('enabled', true)->count())->toBe(count($words))
        ->and(LexiconWord::query()->where('enabled', true)->pluck('word')->sort()->values()->all())
        ->toBe(collect($words)->sort()->values()->all())
        ->and(Entity::query()->whereIn('wikidata_qid', array_column(livePackFile('entities'), 'qid'))->count())
        ->toBe(count(livePackFile('entities')));
});

it('reports everything unchanged on a second sync', function () {
    $sync = app(ContentSync::class);
    $sync->run(ContentPack::load(config('content.path')));

    $report = $sync->run(ContentPack::load(config('content.path')));

    $changes = [SyncReport::CREATED, SyncReport::UPDATED, SyncReport::SUPERSEDED, SyncReport::RETIRED, SyncReport::ENABLED, SyncReport::DISABLED];
    foreach (SyncReport::SECTIONS as $section) {
        foreach ($changes as $action) {
            expect($report->count($section, $action))->toBe(0, "$section $action");
        }
        expect($report->count($section, SyncReport::UNCHANGED))->toBe(count(livePackItems($section)), "$section unchanged");
    }
    expect($report->changed())->toBeFalse();
});

it('syncs every pack competition with its type', function () {
    app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    $competitions = Entity::query()->where('kind', EntityKind::Competition)->with('competition')->get()
        ->mapWithKeys(fn (Entity $e) => [(string) $e->wikidata_qid => [$e->name, $e->competition?->type]])->sortKeys()->all();

    expect($competitions)->toBe([
        'Q11151' => ['FA Cup', CompetitionType::Cup],
        'Q166177' => ["Ballon d'Or", CompetitionType::Award],
        'Q178750' => ['Copa América', CompetitionType::International],
        'Q184795' => ['Copa Libertadores', CompetitionType::Continental],
        'Q18756' => ['UEFA Champions League', CompetitionType::Continental],
        'Q18760' => ['UEFA Europa League', CompetitionType::Continental],
        'Q19317' => ['FIFA World Cup', CompetitionType::International],
        'Q19323' => ["FIFA Women's World Cup", CompetitionType::International],
        'Q202243' => ['Allsvenskan', CompetitionType::League],
        'Q212412' => ['Coupe de France', CompetitionType::Cup],
        'Q213347' => ['English Football League', CompetitionType::League],
        'Q260858' => ['UEFA European Championship', CompetitionType::International],
        'Q40241' => ["UEFA Cup Winners' Cup", CompetitionType::Continental],
        'Q483794' => ['Copa del Rey', CompetitionType::Cup],
        'Q485568' => ['Süper Lig', CompetitionType::League],
        'Q59365764' => ['UEFA Conference League', CompetitionType::Continental],
        'Q59411480' => ["Ballon d'Or Féminin", CompetitionType::Award],
        'Q83145' => ['Africa Cup of Nations', CompetitionType::International],
        'Q9448' => ['Premier League', CompetitionType::League],
    ])->and(Entity::query()->count())->toBe(count(livePackFile('entities')));
});

it('gives every pack item with a context exactly one context row pointing at its entity, and the others none', function () {
    app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    $withContext = 0;
    foreach (LIVE_PACK_GAMES as $file => $game) {
        foreach (livePackFile($file) as $item) {
            $puzzle = Puzzle::query()->where('game', $game)->where('source', PuzzleSource::Seed)->where('label', $item['key'])
                ->where('status', PuzzleStatus::Published)->sole();
            $links = PuzzleEntity::query()->where('puzzle_id', $puzzle->id)->where('role', PuzzleEntityRole::Context)->pluck('entity_id')->all();
            $expected = isset($item['context']) ? [Entity::query()->where('wikidata_qid', $item['context'])->valueOrFail('id')] : [];
            $withContext += isset($item['context']) ? 1 : 0;

            expect($links)->toBe($expected, "$file {$item['key']}");
        }
    }

    // The six hand-written Quickfire items with a context; batch 2 Associations items have none (#122).
    expect($withContext)->toBe(6)
        ->and(PuzzleEntity::query()->where('role', PuzzleEntityRole::Context)->count())->toBe(6);

    // The generated questions have no context: all of them are checked in one query, not one by one.
    $generated = livePackFile('quickfire-generated');
    $stored = DB::table('puzzles')
        ->leftJoin('puzzle_entities', fn (JoinClause $join) => $join->on('puzzle_entities.puzzle_id', '=', 'puzzles.id')
            ->where('puzzle_entities.role', PuzzleEntityRole::Context->value))
        ->where('puzzles.game', Game::Quickfire->value)
        ->where('puzzles.label', 'like', 'gen-%')
        ->selectRaw('count(*) as puzzles, count(puzzles.context_id) as contexts, count(puzzle_entities.id) as links')
        ->sole();

    expect(array_filter(array_column($generated, 'context')))->toBe([])
        ->and([(int) $stored->puzzles, (int) $stored->contexts, (int) $stored->links])->toBe([count($generated), 0, 0]);
});

it('has no associations-generated.json in the pack directory: generated Associations puzzles are gone (#122)', function () {
    expect(file_exists(config('content.path').'/associations-generated.json'))->toBeFalse();
});

it('puts premier-league, world-cup, spain-nt and pl-since-1992 into scopes', function () {
    app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    $scopes = Scope::query()->with('entity')->orderBy('slug')->get()
        ->map(fn (Scope $s) => [$s->slug, $s->name, $s->kind, $s->entity?->wikidata_qid, $s->from_year, $s->to_year])->all();

    expect($scopes)->toBe([
        ['pl-since-1992', 'Premier League since 1992', ScopeKind::Era, 'Q9448', 1992, null],
        ['premier-league', 'Premier League', ScopeKind::Competition, 'Q9448', null, null],
        ['spain-nt', 'Spain', ScopeKind::Nation, 'Q29', null, null],
        ['world-cup', 'World Cup', ScopeKind::Competition, 'Q19317', null, null],
    ]);
});

/**
 * Owner decision 2026-12-06: an item whose sources are all English Wikipedia revision permalinks (1 or 2) needs no
 * second source; the rule is the pack's own.
 *
 * @param  array<string, mixed>  $item
 */
function livePackIsWikipediaOnly(array $item): bool
{
    return ContentPack::isWikipediaOnly($item['sources']);
}

it('holds at least 100 hand-written Quickfire items, each with a difficulty, tags and two sources (a Wikipedia revision alone is enough)', function () {
    $items = livePackFile('quickfire');

    expect(count($items))->toBeGreaterThanOrEqual(100);
    foreach ($items as $item) {
        expect($item['difficulty'] ?? null)->toBeIn([1, 2, 3], "{$item['key']} difficulty")
            ->and($item['tags'] ?? [])->not->toBeEmpty("{$item['key']} tags")
            ->and(count($item['sources']))->toBeGreaterThanOrEqual(livePackIsWikipediaOnly($item) ? 1 : 2, "{$item['key']} sources");
    }
});

it('gives every hand-written Quickfire item that is not Wikipedia-only a source outside the derived group, and none a banned host', function () {
    foreach (livePackFile('quickfire') as $item) {
        $hosts = array_map(fn (array $source) => mb_strtolower((string) parse_url($source['url'], PHP_URL_HOST)), $item['sources']);
        $outside = array_filter($hosts, fn (string $host) => ! collect(LIVE_DERIVED_HOSTS)->contains(
            fn (string $derived) => $host === $derived || str_ends_with($host, ".$derived"),
        ));
        $banned = array_filter($hosts, fn (string $host) => str($host)->contains(LIVE_BANNED_HOSTS));

        expect(livePackIsWikipediaOnly($item) || $outside !== [])->toBeTrue("{$item['key']} cites only the derived group")
            ->and(array_values($banned))->toBe([], "{$item['key']} cites a banned host");
    }
});

it('keeps the generated key prefix out of the hand-written Quickfire items and asks no question twice', function () {
    $items = livePackFile('quickfire');
    $questions = array_count_values(array_map(fn (array $item) => TextNormalizer::norm($item['question']), $items));

    expect(array_values(preg_grep('/^gen-/', array_column($items, 'key'))))->toBe([])
        ->and(array_keys(array_filter($questions, fn (int $times) => $times > 1)))->toBe([]);
});

it('holds no match result, scorer or participant Quickfire item', function () {
    $keys = array_column(livePackItems('quickfire'), 'key');
    $generated = array_column(livePackFile('quickfire-generated'), 'key');

    expect(array_values(preg_grep('/^gen-(result|scorer|participant)-/', $keys)))->toBe([])
        ->and(array_values(preg_grep('/^gen-(winner|shootout)-/', $generated, PREG_GREP_INVERT)))->toBe([]);
});

it('tags the Quickfire items, hand-written and generated, and the hand-written Step by Step items only with entities of the pack or the catalogue snapshot', function (string $section) {
    $missing = array_fill_keys(array_merge(...array_column(livePackItems($section), 'tags')), true);
    expect($missing)->not->toBeEmpty();
    foreach (livePackFile('entities') as $entity) {
        unset($missing[$entity['qid']]);
    }
    foreach (LIVE_SNAPSHOT_ENTITY_FILES as $file) {
        foreach (JsonLines::read(database_path("catalogue/$file.jsonl")) as $line) {
            unset($missing[$line['qid']]);
        }
    }

    expect(array_keys($missing))->toBe([]);
})->with(['quickfire', 'step_by_step']);

it('passes content:sync --dry-run with both Quickfire files and writes nothing', function () {
    $this->artisan('content:sync', ['--dry-run' => true])
        ->expectsOutputToContain('quickfire: '.count(livePackItems('quickfire')).' created')
        ->assertSuccessful();

    expect(Puzzle::query()->count())->toBe(0);
});

it('db:seed publishes every generated Quickfire question and enough of each difficulty for a round', function () {
    $this->seed();

    $published = fn () => Puzzle::query()->where('game', Game::Quickfire)->where('status', PuzzleStatus::Published);

    expect($published()->where('label', 'like', 'gen-%')->count())->toBe(count(livePackFile('quickfire-generated')));
    // A round asks 4 easy, 4 medium and 2 hard questions.
    foreach ([1 => 4, 2 => 4, 3 => 2] as $difficulty => $asked) {
        expect($published()->where('difficulty', $difficulty)->count())->toBeGreaterThanOrEqual($asked, "difficulty $difficulty");
    }
});
