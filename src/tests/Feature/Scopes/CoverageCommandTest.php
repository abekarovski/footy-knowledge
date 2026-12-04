<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\ScopeKind;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\Scope;
use App\Puzzles\ConnectionsSchema;
use App\Scopes\ScopeResolver;
use Illuminate\Support\Facades\Artisan;

// scopes:coverage: published puzzles per scope and game, Quickfire's, Step by Step's and Associations' per difficulty
// too, and every combination below what one round of that game needs (Round::puzzlesNeeded()). Club scopes; a puzzle's
// only link is its context, so the scope's club puts it inside (without a context it links nothing). puzzle_scopes is
// derived by ScopeResolver, never written here.

function covScope(string $slug): Entity
{
    $club = app(EntityWriter::class)->create(EntityKind::Club, "Club of $slug");
    Scope::query()->create(['slug' => $slug, 'name' => "Scope $slug", 'kind' => ScopeKind::Club, 'entity_id' => $club->id]);

    return $club;
}

/** $count puzzles of $game with $context as their only link; without a context they link nothing. */
function covPuzzles(Game $game, ?Entity $context, int $count, PuzzleStatus $status = PuzzleStatus::Published, ?int $difficulty = null): void
{
    static $n = 0;
    $answer = fn (string $text) => ['text' => $text, 'entity_id' => null];
    for ($i = 0; $i < $count; $i++) {
        $n++;
        [$content, $solution] = match ($game) {
            Game::Quickfire => [
                ['question' => "Coverage question $n?", 'options' => ['A', 'B', 'C', 'D']],
                ['answer_index' => 0],
            ],
            Game::Connections => [
                ['title' => "Coverage connections $n"],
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
        Puzzle::query()->create([
            'game' => $game, 'source' => PuzzleSource::Authored, 'status' => $status, 'context_id' => $context?->id,
            'difficulty' => $difficulty, 'content' => $content, 'solution' => $solution,
        ]);
    }
}

function covQuickfire(Entity $context, int $count, PuzzleStatus $status = PuzzleStatus::Published, ?int $difficulty = null): void
{
    covPuzzles(Game::Quickfire, $context, $count, $status, $difficulty);
}

function covRun(): string
{
    app(ScopeResolver::class)->resolve();
    expect(Artisan::call('scopes:coverage'))->toBe(0);

    return Artisan::output();
}

it('prints the published puzzles per scope and game, and every combination below the minimum', function () {
    $nine = covScope('nine');
    covQuickfire($nine, 9);
    $ten = covScope('ten');
    covQuickfire($ten, 10);
    covScope('empty');

    expect(covRun())->toBe(implode("\n", [
        'empty connections: 0 published, minimum 1',
        'empty quickfire: 0 published, minimum 10',
        'empty quickfire by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'empty step_by_step: 0 published, minimum 1',
        'empty step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'empty associations: 0 published, minimum 1',
        'empty associations by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'nine connections: 0 published, minimum 1',
        'nine quickfire: 9 published, minimum 10',
        'nine quickfire by difficulty: easy 0, medium 0, hard 0, unrated 9',
        'nine step_by_step: 0 published, minimum 1',
        'nine step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'nine associations: 0 published, minimum 1',
        'nine associations by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'ten connections: 0 published, minimum 1',
        'ten quickfire: 10 published, minimum 10',
        'ten quickfire by difficulty: easy 0, medium 0, hard 0, unrated 10',
        'ten step_by_step: 0 published, minimum 1',
        'ten step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'ten associations: 0 published, minimum 1',
        'ten associations by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'all quickfire by difficulty: easy 0, medium 0, hard 0, unrated 19',
        'all step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'all associations by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'Below the minimum:',
        '  empty connections: 0 of 1',
        '  empty quickfire: 0 of 10',
        '  empty step_by_step: 0 of 1',
        '  empty associations: 0 of 1',
        '  nine connections: 0 of 1',
        '  nine quickfire: 9 of 10',
        '  nine step_by_step: 0 of 1',
        '  nine associations: 0 of 1',
        '  ten connections: 0 of 1',
        '  ten step_by_step: 0 of 1',
        '  ten associations: 0 of 1',
    ])."\n");
});

it('lists a scope with 9 published Quickfire puzzles below the minimum, and not with 10', function () {
    $club = covScope('world-cup');
    covQuickfire($club, 9);

    $output = covRun();
    expect($output)->toContain("world-cup quickfire: 9 published, minimum 10\n")
        ->and($output)->toContain("  world-cup quickfire: 9 of 10\n");

    covQuickfire($club, 1);

    $output = covRun();
    expect($output)->toContain("world-cup quickfire: 10 published, minimum 10\n")
        ->and($output)->not->toContain('world-cup quickfire: 10 of 10')
        ->and($output)->not->toContain('of 10');
});

it('lists a scope with no puzzle_scopes row below the minimum for all four games', function () {
    covScope('premier-league');

    $output = covRun();
    foreach (['connections' => 1, 'quickfire' => 10, 'step_by_step' => 1, 'associations' => 1] as $game => $minimum) {
        expect($output)->toContain("premier-league $game: 0 published, minimum $minimum\n")
            ->and($output)->toContain("  premier-league $game: 0 of $minimum\n");
    }
});

it('counts neither draft, review nor retired puzzles', function () {
    $club = covScope('spain-nt');
    covQuickfire($club, 10, PuzzleStatus::Draft);
    covQuickfire($club, 10, PuzzleStatus::Review);
    covQuickfire($club, 10, PuzzleStatus::Retired);
    covQuickfire($club, 2);

    expect(covRun())->toContain("spain-nt quickfire: 2 published, minimum 10\n")
        ->toContain("  spain-nt quickfire: 2 of 10\n");
});

it('prints none below the minimum when every scope covers every game, never a Longest Word line, and exits 0', function () {
    $club = covScope('covered');
    covPuzzles(Game::Quickfire, $club, 10);
    covPuzzles(Game::Connections, $club, 1);
    covPuzzles(Game::StepByStep, $club, 2);
    covPuzzles(Game::Associations, $club, 1);
    // Retired puzzles never count.
    covPuzzles(Game::Connections, $club, 3, PuzzleStatus::Retired);

    expect(covRun())->toBe(implode("\n", [
        'covered connections: 1 published, minimum 1',
        'covered quickfire: 10 published, minimum 10',
        'covered quickfire by difficulty: easy 0, medium 0, hard 0, unrated 10',
        'covered step_by_step: 2 published, minimum 1',
        'covered step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 2',
        'covered associations: 1 published, minimum 1',
        'covered associations by difficulty: easy 0, medium 0, hard 0, unrated 1',
        'all quickfire by difficulty: easy 0, medium 0, hard 0, unrated 10',
        'all step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 2',
        'all associations by difficulty: easy 0, medium 0, hard 0, unrated 1',
        'Below the minimum: none',
    ])."\n");
    $this->artisan('scopes:coverage')
        ->doesntExpectOutputToContain('longest_word')
        ->assertExitCode(0);
});

it('counts the published Quickfire puzzles per difficulty for each scope and for all of them, and exits 0', function () {
    $club = covScope('rated');
    foreach ([1, 1, 2, 3, null] as $difficulty) {
        covQuickfire($club, 1, difficulty: $difficulty);
    }
    // Only published Quickfire puzzles count.
    covQuickfire($club, 1, PuzzleStatus::Draft, 1);
    covQuickfire($club, 1, PuzzleStatus::Review, 2);
    covQuickfire($club, 1, PuzzleStatus::Retired, 3);
    covPuzzles(Game::Connections, $club, 1, difficulty: 1);
    // In no scope: in the pool of an unscoped round only.
    covQuickfire(app(EntityWriter::class)->create(EntityKind::Club, 'Club of no scope'), 2, difficulty: 3);

    expect(covRun())->toBe(implode("\n", [
        'rated connections: 1 published, minimum 1',
        'rated quickfire: 5 published, minimum 10',
        'rated quickfire by difficulty: easy 2, medium 1, hard 1, unrated 1',
        'rated step_by_step: 0 published, minimum 1',
        'rated step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'rated associations: 0 published, minimum 1',
        'rated associations by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'all quickfire by difficulty: easy 2, medium 1, hard 3, unrated 1',
        'all step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'all associations by difficulty: easy 0, medium 0, hard 0, unrated 0',
        'Below the minimum:',
        '  rated quickfire: 5 of 10',
        '  rated step_by_step: 0 of 1',
        '  rated associations: 0 of 1',
    ])."\n");
});

it('says so when there is no scope', function () {
    $this->artisan('scopes:coverage')
        ->expectsOutput('No scopes.')
        ->expectsOutput('all quickfire by difficulty: easy 0, medium 0, hard 0, unrated 0')
        ->expectsOutput('all step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0')
        ->expectsOutput('all associations by difficulty: easy 0, medium 0, hard 0, unrated 0')
        ->expectsOutput('Below the minimum: none')
        ->assertExitCode(0);
});

it('counts the published Step by Step puzzles per difficulty, overall and for each scope by slug', function () {
    $beta = covScope('beta');
    $alpha = covScope('alpha');
    // A second scope around the same club: a puzzle in two scopes is still one puzzle in the overall line.
    Scope::query()->create(['slug' => 'alpha-again', 'name' => 'Scope alpha again', 'kind' => ScopeKind::Club, 'entity_id' => $alpha->id]);
    covScope('empty');

    covPuzzles(Game::StepByStep, $alpha, 3, difficulty: 1);
    covPuzzles(Game::StepByStep, $alpha, 2, difficulty: 2);
    covPuzzles(Game::StepByStep, $alpha, 1);
    covPuzzles(Game::StepByStep, $beta, 4, difficulty: 3);
    covPuzzles(Game::StepByStep, $beta, 1, difficulty: 2);
    // In no scope: only the overall line counts it.
    covPuzzles(Game::StepByStep, null, 5, difficulty: 1);
    // Neither another game nor an unpublished puzzle counts.
    covPuzzles(Game::Quickfire, $alpha, 2, difficulty: 1);
    covPuzzles(Game::Connections, $beta, 1, difficulty: 2);
    covPuzzles(Game::StepByStep, $alpha, 2, PuzzleStatus::Retired, 1);
    covPuzzles(Game::StepByStep, $beta, 2, PuzzleStatus::Draft, 2);
    covPuzzles(Game::StepByStep, $beta, 2, PuzzleStatus::Review, 3);
    covPuzzles(Game::StepByStep, null, 1, PuzzleStatus::Retired);

    $output = covRun();
    $difficulty = array_values(preg_grep('/ step_by_step by difficulty: /', explode("\n", $output)));

    expect($output)->toContain("alpha step_by_step: 6 published, minimum 1\n")
        ->and($difficulty)->toBe([
            'alpha step_by_step by difficulty: easy 3, medium 2, hard 0, unrated 1',
            'alpha-again step_by_step by difficulty: easy 3, medium 2, hard 0, unrated 1',
            'beta step_by_step by difficulty: easy 0, medium 1, hard 4, unrated 0',
            'empty step_by_step by difficulty: easy 0, medium 0, hard 0, unrated 0',
            'all step_by_step by difficulty: easy 8, medium 3, hard 4, unrated 1',
        ]);
});

it('counts the published Associations puzzles per difficulty for each scope and for all of them', function () {
    $zeta = covScope('zeta');
    $alpha = covScope('alpha');
    covPuzzles(Game::Associations, $zeta, 1, difficulty: 3);
    covPuzzles(Game::Associations, $alpha, 1, difficulty: 1);
    covPuzzles(Game::Associations, $alpha, 2, difficulty: 2);
    covPuzzles(Game::Associations, $alpha, 3, difficulty: 3);
    covPuzzles(Game::Associations, $alpha, 4);
    // Retired and draft puzzles never count; another game's difficulty is its own line.
    covPuzzles(Game::Associations, $alpha, 2, PuzzleStatus::Retired, 1);
    covPuzzles(Game::Associations, $alpha, 1, PuzzleStatus::Draft, 1);
    covPuzzles(Game::Connections, $alpha, 1, difficulty: 2);
    // In no scope: in the pool of an unscoped round only.
    covPuzzles(Game::Associations, app(EntityWriter::class)->create(EntityKind::Club, 'Club of no scope'), 2, difficulty: 1);

    $output = covRun();
    expect($output)->toContain("alpha associations: 10 published, minimum 1\nalpha associations by difficulty: easy 1, medium 2, hard 3, unrated 4\n")
        ->toContain("zeta associations: 1 published, minimum 1\nzeta associations by difficulty: easy 0, medium 0, hard 1, unrated 0\n")
        ->toContain("all associations by difficulty: easy 3, medium 2, hard 4, unrated 4\n");
});
