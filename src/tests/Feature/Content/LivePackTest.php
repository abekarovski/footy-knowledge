<?php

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

/** Pack file of each puzzle game. */
const LIVE_PACK_GAMES = [
    'quickfire' => Game::Quickfire,
    'connections' => Game::Connections,
    'step_by_step' => Game::StepByStep,
    'associations' => Game::Associations,
];

it('validates with zero errors', function () {
    $pack = ContentPack::load(config('content.path'));

    expect(config('content.path'))->toBe(database_path('content'))
        ->and($pack->errors())->toBe([])
        ->and($pack->quickfire())->toHaveCount(count(livePackFile('quickfire')))
        ->and($pack->words())->toHaveCount(count(livePackFile('words')));
});

it('syncs into an empty database: one published puzzle per pack item and every pack word enabled', function () {
    expect(Puzzle::query()->count())->toBe(0)
        ->and(LexiconWord::query()->count())->toBe(0);

    $report = app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    foreach (LIVE_PACK_GAMES as $file => $game) {
        $keys = array_column(livePackFile($file), 'key');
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
        expect($report->count($section, SyncReport::UNCHANGED))->toBe(count(livePackFile($section)), "$section unchanged");
    }
    expect($report->changed())->toBeFalse();
});

it('syncs the five competitions with their types', function () {
    app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    $competitions = Entity::query()->where('kind', EntityKind::Competition)->with('competition')->get()
        ->mapWithKeys(fn (Entity $e) => [(string) $e->wikidata_qid => [$e->name, $e->competition?->type]])->sortKeys()->all();

    expect($competitions)->toBe([
        'Q166177' => ["Ballon d'Or", CompetitionType::Award],
        'Q18756' => ['UEFA Champions League', CompetitionType::Continental],
        'Q19317' => ['FIFA World Cup', CompetitionType::International],
        'Q260858' => ['UEFA European Championship', CompetitionType::International],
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

    expect($withContext)->toBe(7)
        ->and(PuzzleEntity::query()->where('role', PuzzleEntityRole::Context)->count())->toBe(7);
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
