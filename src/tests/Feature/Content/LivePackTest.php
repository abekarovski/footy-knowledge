<?php

use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Models\Entity;
use App\Models\LexiconWord;
use App\Models\Puzzle;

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
