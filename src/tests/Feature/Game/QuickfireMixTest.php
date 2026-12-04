<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Enums\ScopeKind;
use App\Game\NoContentException;
use App\Game\Rounds\QuickfireRound;
use App\Game\Rounds\Rounds;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Scopes\ScopeResolver;

// The Quickfire picker: 10 questions, 4 easy, 4 medium (difficulty 2 or none) and 2 hard, asked in that order. A
// level that is short is filled from the adjacent one (easy and hard from medium, medium from easy), then from the
// other outer one. Fewer than 10 questions in all is the only failure.

function qmPuzzle(?int $difficulty, ?Entity $context = null, PuzzleStatus $status = PuzzleStatus::Published): Puzzle
{
    static $n = 0;
    $n++;

    return Puzzle::query()->create([
        'game' => Game::Quickfire, 'source' => PuzzleSource::Authored, 'status' => $status,
        'content' => ['question' => "Mix question $n?", 'options' => ['A', 'B', 'C', 'D']],
        'solution' => ['answer_index' => 0],
        'context_id' => $context?->id,
        'difficulty' => $difficulty,
    ]);
}

/**
 * Published puzzles: $easy of difficulty 1, $medium of 2, $hard of 3 and $unrated without one.
 *
 * @return list<int>
 */
function qmPool(int $easy, int $medium, int $hard, int $unrated = 0, ?Entity $context = null): array
{
    $ids = [];
    foreach ([[1, $easy], [2, $medium], [3, $hard], [null, $unrated]] as [$difficulty, $count]) {
        for ($i = 0; $i < $count; $i++) {
            $ids[] = qmPuzzle($difficulty, $context)->id;
        }
    }

    return $ids;
}

/** @return list<int> */
function qmPick(?Scope $scope = null, ?RoundSet $previous = null): array
{
    return Rounds::for(Game::Quickfire)->prepare($scope, $previous)['puzzle_ids'];
}

/**
 * The difficulty of each picked puzzle, in the order asked.
 *
 * @param  list<int>  $ids
 * @return list<int|null>
 */
function qmLevels(array $ids): array
{
    $levels = Puzzle::query()->whereIn('id', $ids)->pluck('difficulty', 'id');

    return array_map(fn (int $id) => $levels[$id], $ids);
}

/**
 * The round set of an earlier battle whose Quickfire round asked these puzzles.
 *
 * @param  list<int>  $ids
 */
function qmPreviousSet(array $ids): RoundSet
{
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    $round = Round::query()->create(['round_set_id' => $set->id, 'game' => Game::Quickfire, 'position' => 1]);
    foreach ($ids as $i => $id) {
        $round->roundPuzzles()->create(['puzzle_id' => $id, 'position' => $i + 1]);
    }

    return $set;
}

it('asks 4 easy, then 4 medium, then 2 hard questions', function () {
    qmPool(6, 6, 4);
    qmPuzzle(1, status: PuzzleStatus::Draft);
    qmPuzzle(3, status: PuzzleStatus::Retired);
    $published = Puzzle::query()->where('status', PuzzleStatus::Published)->pluck('id')->all();

    foreach (range(1, 5) as $draw) {
        $ids = qmPick();

        expect(qmLevels($ids))->toBe([1, 1, 1, 1, 2, 2, 2, 2, 3, 3])
            ->and(array_unique($ids))->toHaveCount(10)
            ->and(array_diff($ids, $published))->toBe([]);
    }
});

it('fills a scope\'s easy shortfall from medium and takes nothing outside the scope', function () {
    $writer = app(EntityWriter::class);
    $club = $writer->create(EntityKind::Club, 'Mix club');
    $scope = Scope::query()->create(['slug' => 'quickfire-mix', 'name' => 'Quickfire mix', 'kind' => ScopeKind::Club, 'entity_id' => $club->id]);
    app(ScopeResolver::class)->resolve();
    $inScope = qmPool(2, 10, 3, context: $club);
    qmPool(10, 10, 10, context: $writer->create(EntityKind::Club, 'Other club'));

    foreach (range(1, 5) as $draw) {
        $ids = qmPick($scope);

        expect(qmLevels($ids))->toBe([1, 1, 2, 2, 2, 2, 2, 2, 3, 3])
            ->and(array_unique($ids))->toHaveCount(10)
            ->and(array_diff($ids, $inScope))->toBe([]);
    }
});

it('fills a short level from the adjacent level first, then from the other outer one', function (array $pool, array $levels) {
    qmPool(...$pool);

    foreach (range(1, 3) as $draw) {
        $ids = qmPick();

        expect(qmLevels($ids))->toBe($levels)
            ->and(array_unique($ids))->toHaveCount(10);
    }
})->with([
    'no hard question: from medium' => [[6, 6, 0], [1, 1, 1, 1, 2, 2, 2, 2, 2, 2]],
    'no medium question: from easy before hard' => [[8, 0, 8], [1, 1, 1, 1, 1, 1, 1, 1, 3, 3]],
    'no easy question, medium used up: from hard' => [[0, 4, 10], [2, 2, 2, 2, 3, 3, 3, 3, 3, 3]],
    'no hard question, medium used up: from easy' => [[10, 4, 0], [1, 1, 1, 1, 1, 1, 2, 2, 2, 2]],
    'easy short by 2 with 1 medium left: medium, then hard' => [[2, 5, 10], [1, 1, 2, 2, 2, 2, 2, 3, 3, 3]],
    'medium short by 2 with 1 easy left: easy, then hard' => [[5, 2, 10], [1, 1, 1, 1, 1, 2, 2, 3, 3, 3]],
]);

it('counts a question without a difficulty as medium', function () {
    qmPool(0, 0, 0, 10);
    expect(qmPick())->toHaveCount(10);

    qmPool(4, 0, 2);
    foreach (range(1, 3) as $draw) {
        // The 4 easy and 2 hard are the only rated ones: the 4 in the middle are unrated.
        expect(qmLevels(qmPick()))->toBe([1, 1, 1, 1, null, null, null, null, 3, 3]);
    }
});

it('fails only when fewer than 10 questions exist in total', function () {
    qmPool(3, 3, 3);
    qmPuzzle(2, status: PuzzleStatus::Draft);
    qmPuzzle(2, status: PuzzleStatus::Retired);

    expect(fn () => qmPick())->toThrow(NoContentException::class, 'Fewer than 10 published Quickfire puzzles: run the database seeder.');

    qmPuzzle(3);
    expect(qmLevels(qmPick()))->toBe([1, 1, 1, 2, 2, 2, 3, 3, 3, 3]);
});

it('leaves out the previous battle\'s questions on a Rematch when 10 others exist', function () {
    qmPool(8, 8, 4);
    $first = qmPick();
    $previous = qmPreviousSet($first);

    foreach (range(1, 5) as $draw) {
        $ids = qmPick(previous: $previous);

        expect(array_intersect($ids, $first))->toBe([])
            ->and(qmLevels($ids))->toBe([1, 1, 1, 1, 2, 2, 2, 2, 3, 3]);
    }
});

it('fills a level the Rematch exclusion leaves short from the other questions, not from the previous ones', function () {
    $easy = qmPool(4, 0, 0);
    qmPool(0, 12, 4);
    $first = qmPick();
    expect(array_diff($easy, $first))->toBe([]);

    $ids = qmPick(previous: qmPreviousSet($first));

    expect(array_intersect($ids, $first))->toBe([])
        ->and(qmLevels($ids))->toBe([2, 2, 2, 2, 2, 2, 2, 2, 3, 3]);
});

it('picks again from every question on a Rematch when fewer than 10 others exist', function () {
    qmPool(5, 5, 2);
    $first = qmPick();

    $ids = qmPick(previous: qmPreviousSet($first));

    expect(qmLevels($ids))->toBe([1, 1, 1, 1, 2, 2, 2, 2, 3, 3])
        ->and(array_unique($ids))->toHaveCount(10);
});

it('mixes a round as 40 % easy, 40 % medium and the rest hard', function (int $count, array $mix) {
    expect(QuickfireRound::mix($count))->toBe($mix);
})->with([
    'ten' => [10, [1 => 4, 2 => 4, 3 => 2]],
    'seven' => [7, [1 => 3, 2 => 3, 3 => 1]],
]);
