<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\ScopeKind;
use App\Game\GameService;
use App\Game\NoContentException;
use App\Game\Rounds\Rounds;
use App\Models\Entity;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\RoundPuzzle;
use App\Models\Scope;
use App\Models\User;
use App\Puzzles\ConnectionsSchema;
use App\Scopes\ScopeResolver;
use Illuminate\Support\Facades\DB;

// The puzzle picker with a scope: only published puzzles of the game with a puzzle_scopes row for it. The scope
// is a club scope; a puzzle's only link is its context (a club), so the scope's club puts it inside and any other
// club keeps it out. puzzle_scopes is always derived by ScopeResolver, never written here.

function spkClub(string $name): Entity
{
    return app(EntityWriter::class)->create(EntityKind::Club, $name);
}

function spkScope(Entity $club): Scope
{
    return Scope::query()->create(['slug' => 'scoped-pick', 'name' => 'Scoped pick', 'kind' => ScopeKind::Club, 'entity_id' => $club->id]);
}

/** A valid puzzle of $game whose solution links no entity: its context is its only link. */
function spkPuzzle(Game $game, ?Entity $context, PuzzleStatus $status = PuzzleStatus::Published, ?PuzzleCategory $category = null): Puzzle
{
    static $n = 0;
    $n++;
    $answer = fn (string $text) => ['text' => $text, 'entity_id' => null];

    [$content, $solution] = match ($game) {
        Game::Quickfire => [
            ['question' => "Scoped question $n?", 'options' => ['A', 'B', 'C', 'D']],
            ['answer_index' => 0],
        ],
        Game::Connections => [
            ['title' => "Scoped connections $n"],
            ['pairs' => array_map(fn (int $i) => ['left' => $answer("Left $i"), 'right' => $answer("Right $i")], range(0, ConnectionsSchema::PAIRS - 1))],
        ],
        Game::StepByStep => [
            ['steps' => array_map(fn (int $i) => "Step $i", range(1, 7))],
            ['answer' => $answer("Steps answer $n"), 'extra_aliases' => []],
        ],
        Game::Associations => [
            ['columns' => array_map(fn (string $key) => ['key' => $key, 'clues' => ["$key 1", "$key 2", "$key 3", "$key 4"]], ['A', 'B', 'C', 'D'])],
            [
                'columns' => array_map(fn (string $key) => ['key' => $key, 'answer' => $answer("Column $key"), 'extra_aliases' => []], ['A', 'B', 'C', 'D']),
                'final' => ['text' => "Final $n", 'accept' => [], 'keyword_groups' => []],
            ],
        ],
        Game::LongestWord => throw new LogicException('Longest Word has no puzzles.'),
    };

    return Puzzle::query()->create([
        'game' => $game, 'category' => $category, 'source' => PuzzleSource::Authored, 'status' => $status,
        'content' => $content, 'solution' => $solution, 'context_id' => $context?->id,
    ]);
}

/**
 * $count published puzzles of $game with $context.
 *
 * @return list<int>
 */
function spkPuzzles(Game $game, ?Entity $context, int $count): array
{
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $ids[] = spkPuzzle($game, $context)->id;
    }
    sort($ids);

    return $ids;
}

function spkResolve(): void
{
    app(ScopeResolver::class)->resolve();
}

function spkInScope(Puzzle $puzzle, Scope $scope): bool
{
    return DB::table('puzzle_scopes')->where('puzzle_id', $puzzle->id)->where('scope_id', $scope->id)->exists();
}

/** @return list<int> */
function spkPicked(Game $game, ?Scope $scope = null): array
{
    $ids = Rounds::for($game)->prepare($scope)['puzzle_ids'];
    sort($ids);

    return $ids;
}

dataset('scoped games', [
    'quickfire' => [Game::Quickfire, 10],
    'connections' => [Game::Connections, 1],
    'step by step' => [Game::StepByStep, 1],
    'associations' => [Game::Associations, 1],
]);

it('needs one round of puzzles per game, and none for Longest Word', function () {
    $needed = [];
    foreach (Rounds::all() as $handler) {
        $needed[$handler->game()->value] = $handler->puzzlesNeeded();
    }

    expect($needed)->toBe(['longest_word' => 0, 'connections' => 1, 'quickfire' => 10, 'step_by_step' => 1, 'associations' => 1]);

    config(['game.quickfire.questions' => 7]);
    expect(Rounds::for(Game::Quickfire)->puzzlesNeeded())->toBe(7);
});

it('picks only published puzzles of the game that belong to the scope', function (Game $game, int $needed) {
    $club = spkClub('Scope club');
    $other = spkClub('Other club');
    $scope = spkScope($club);
    spkResolve();

    $inScope = spkPuzzles($game, $club, $needed);
    // Outside the scope: another club's context, no link at all, or another game inside the scope.
    spkPuzzles($game, $other, $needed + 3);
    spkPuzzles($game, null, $needed + 3);
    spkPuzzles($game === Game::Quickfire ? Game::Connections : Game::Quickfire, $club, 10);
    // Inside the scope, but not published.
    $draft = spkPuzzle($game, $club, PuzzleStatus::Draft);
    $retired = spkPuzzle($game, $club, PuzzleStatus::Retired);
    $review = spkPuzzle($game, $club, PuzzleStatus::Review);

    expect(spkInScope($draft, $scope))->toBeTrue()
        ->and(spkInScope($retired, $scope))->toBeTrue()
        ->and(spkInScope($review, $scope))->toBeTrue();
    foreach (range(1, 5) as $draw) {
        expect(spkPicked($game, $scope))->toBe($inScope);
    }
})->with('scoped games');

it('throws NoContentException when the scope has fewer published puzzles than one round needs', function (Game $game, int $needed) {
    $club = spkClub('Scope club');
    $scope = spkScope($club);
    spkResolve();

    spkPuzzles($game, $club, $needed - 1);
    spkPuzzles($game, spkClub('Other club'), $needed + 3);
    spkPuzzle($game, $club, PuzzleStatus::Draft);
    spkPuzzle($game, $club, PuzzleStatus::Retired);

    expect(fn () => Rounds::for($game)->prepare($scope))->toThrow(NoContentException::class);
    // Without the scope the same puzzles are enough.
    expect(spkPicked($game))->toHaveCount($needed);
})->with('scoped games');

it('draws from every published puzzle of the game without a scope', function (Game $game, int $needed) {
    $club = spkClub('Scope club');
    spkScope($club);
    spkResolve();

    $outside = spkPuzzles($game, spkClub('Other club'), $needed);
    spkPuzzle($game, $club, PuzzleStatus::Draft);
    spkPuzzle($game, $club, PuzzleStatus::Retired);

    expect(spkPicked($game))->toBe($outside);
})->with('scoped games');

/**
 * How often each puzzle comes out of $draws Connections picks.
 *
 * @return array<int, int> puzzle id => draws
 */
function spkDraws(int $draws, ?Scope $scope = null): array
{
    $hits = [];
    for ($i = 0; $i < $draws; $i++) {
        $id = spkPicked(Game::Connections, $scope)[0];
        $hits[$id] = ($hits[$id] ?? 0) + 1;
    }

    return $hits;
}

// Two groups, so the lone puzzle is expected in 100 of 200 draws; the bounds are about 5.7 standard deviations away.
it('draws a Connections category evenly, then a puzzle in it', function (?PuzzleCategory $large) {
    for ($i = 0; $i < 30; $i++) {
        spkPuzzle(Game::Connections, null, category: $large);
    }
    $lone = spkPuzzle(Game::Connections, null, category: PuzzleCategory::ClubFounded);

    $hits = spkDraws(200);

    expect($hits[$lone->id] ?? 0)->toBeGreaterThanOrEqual(60)->toBeLessThanOrEqual(140)
        ->and(count($hits))->toBeGreaterThan(1);
})->with([
    'a large category' => [PuzzleCategory::ClubCity],
    'the puzzles without a category, one group of their own' => [null],
]);

it('narrows the scope inside the drawn Connections category', function () {
    $club = spkClub('Scope club');
    $other = spkClub('Other club');
    $scope = spkScope($club);
    spkResolve();
    $city = spkPuzzle(Game::Connections, $club, category: PuzzleCategory::ClubCity);
    $plain = spkPuzzle(Game::Connections, $club);
    // Outside the scope: more of a category the scope has, and a category it has nothing of.
    for ($i = 0; $i < 3; $i++) {
        spkPuzzle(Game::Connections, $other, category: PuzzleCategory::ClubCity);
        spkPuzzle(Game::Connections, $other, category: PuzzleCategory::ClubFounded);
    }

    // 40 draws between two groups: missing one of them happens once in 2^39 runs.
    expect(array_keys(spkDraws(40, $scope)))->toEqualCanonicalizing([$city->id, $plain->id]);
});

it('starts a game from a scope and stores it on the round set', function () {
    seedContent();
    $club = spkClub('Scope club');
    $scope = spkScope($club);
    spkResolve();
    $inScope = [
        ...spkPuzzles(Game::Quickfire, $club, 10),
        ...spkPuzzles(Game::Connections, $club, 1),
        ...spkPuzzles(Game::StepByStep, $club, 1),
        ...spkPuzzles(Game::Associations, $club, 1),
    ];
    sort($inScope);
    $user = User::factory()->create();

    $play = app(GameService::class)->start($user, $scope);

    $picked = RoundPuzzle::query()->whereIn('round_id', $play->roundSet->rounds()->pluck('id'))->orderBy('puzzle_id')->pluck('puzzle_id')->all();
    expect($play->roundSet->scope_id)->toBe($scope->id)
        ->and($play->roundSet->scope->is($scope))->toBeTrue()
        ->and($play->roundSet->rounds()->count())->toBe(5)
        ->and($picked)->toBe($inScope);

    $unscoped = app(GameService::class)->start($user);
    expect($unscoped->roundSet->scope_id)->toBeNull();
});

it('lets no player choose a scope', function () {
    seedContent();
    $club = spkClub('Scope club');
    $scope = spkScope($club);
    spkResolve();

    $game = startGame(User::factory()->create());
    test()->postJson('/api/games', ['scope_id' => $scope->id, 'scope' => $scope->slug])->assertCreated();

    expect(Play::query()->with('roundSet')->get()->map(fn (Play $p) => $p->roundSet->scope_id)->all())->toBe([null, null])
        ->and(json_encode($game))->not->toContain('scope');
});
