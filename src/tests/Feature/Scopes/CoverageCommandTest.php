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
use App\Scopes\ScopeResolver;
use Illuminate\Support\Facades\Artisan;

// scopes:coverage: published puzzles per scope and game, every combination below what one round of that game
// needs (Round::puzzlesNeeded()), and the published puzzles per difficulty (1, 2, 3 and none). Club scopes; a
// Quickfire puzzle's only link is its context, so the scope's club puts it inside. puzzle_scopes is derived by
// ScopeResolver, never written here.

function covScope(string $slug): Entity
{
    $club = app(EntityWriter::class)->create(EntityKind::Club, "Club of $slug");
    Scope::query()->create(['slug' => $slug, 'name' => "Scope $slug", 'kind' => ScopeKind::Club, 'entity_id' => $club->id]);

    return $club;
}

/** $count puzzles of $game with $context as their only link. */
function covPuzzles(
    Game $game,
    Entity $context,
    int $count,
    PuzzleStatus $status = PuzzleStatus::Published,
    ?int $difficulty = null,
): void {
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
                ['pairs' => array_map(fn (int $i) => ['left' => $answer("Left $i"), 'right' => $answer("Right $i")], range(0, 9))],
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
            'game' => $game, 'source' => PuzzleSource::Authored, 'status' => $status, 'context_id' => $context->id,
            'content' => $content, 'solution' => $solution, 'difficulty' => $difficulty,
        ]);
    }
}

function covQuickfire(Entity $context, int $count, PuzzleStatus $status = PuzzleStatus::Published): void
{
    covPuzzles(Game::Quickfire, $context, $count, $status);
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
        'empty step_by_step: 0 published, minimum 1',
        'empty associations: 0 published, minimum 1',
        'nine connections: 0 published, minimum 1',
        'nine quickfire: 9 published, minimum 10',
        'nine step_by_step: 0 published, minimum 1',
        'nine associations: 0 published, minimum 1',
        'ten connections: 0 published, minimum 1',
        'ten quickfire: 10 published, minimum 10',
        'ten step_by_step: 0 published, minimum 1',
        'ten associations: 0 published, minimum 1',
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
        'By difficulty (published):',
        '  nine quickfire: 1: 0, 2: 0, 3: 0, none: 9',
        '  ten quickfire: 1: 0, 2: 0, 3: 0, none: 10',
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
        'covered step_by_step: 2 published, minimum 1',
        'covered associations: 1 published, minimum 1',
        'Below the minimum: none',
        'By difficulty (published):',
        '  covered connections: 1: 0, 2: 0, 3: 0, none: 1',
        '  covered quickfire: 1: 0, 2: 0, 3: 0, none: 10',
        '  covered step_by_step: 1: 0, 2: 0, 3: 0, none: 2',
        '  covered associations: 1: 0, 2: 0, 3: 0, none: 1',
    ])."\n");
    $this->artisan('scopes:coverage')
        ->doesntExpectOutputToContain('longest_word')
        ->assertExitCode(0);
});

it('says so when there is no scope', function () {
    $this->artisan('scopes:coverage')
        ->expectsOutput('No scopes.')
        ->expectsOutput('Below the minimum: none')
        ->expectsOutput('By difficulty (published): none')
        ->assertExitCode(0);
});

it('counts the published puzzles of each difficulty per scope and game, scopes by slug and games in play order', function () {
    $zeta = covScope('zeta');
    $alpha = covScope('alpha');
    covScope('empty');
    covPuzzles(Game::Associations, $zeta, 1, difficulty: 3);
    covPuzzles(Game::Associations, $alpha, 1, difficulty: 1);
    covPuzzles(Game::Associations, $alpha, 2, difficulty: 2);
    covPuzzles(Game::Associations, $alpha, 3, difficulty: 3);
    covPuzzles(Game::Associations, $alpha, 4);
    covPuzzles(Game::Connections, $alpha, 1, difficulty: 2);
    covPuzzles(Game::Quickfire, $alpha, 2, difficulty: 1);
    // Retired and draft puzzles never count.
    covPuzzles(Game::Associations, $alpha, 2, PuzzleStatus::Retired, 1);
    covPuzzles(Game::StepByStep, $alpha, 1, PuzzleStatus::Draft, 1);

    expect(covRun())->toEndWith(implode("\n", [
        '  zeta step_by_step: 0 of 1',
        'By difficulty (published):',
        '  alpha connections: 1: 0, 2: 1, 3: 0, none: 0',
        '  alpha quickfire: 1: 2, 2: 0, 3: 0, none: 0',
        '  alpha associations: 1: 1, 2: 2, 3: 3, none: 4',
        '  zeta associations: 1: 0, 2: 0, 3: 1, none: 0',
    ])."\n");
});

it('prints no difficulty line when no scope has a published puzzle', function () {
    $club = covScope('drafts-only');
    covPuzzles(Game::Associations, $club, 2, PuzzleStatus::Draft, 1);

    expect(covRun())->toEndWith("  drafts-only associations: 0 of 1\nBy difficulty (published): none\n");
});
