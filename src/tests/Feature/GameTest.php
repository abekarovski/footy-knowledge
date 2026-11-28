<?php

use App\Game\RoundType;
use App\Models\Game;
use App\Models\User;

beforeEach(fn () => seedContent());

it('starts a game with five rounds', function () {
    $game = startGame();

    expect($game['status'])->toBe('in_progress')
        ->and($game['total'])->toBe(0)
        ->and($game['max'])->toBe(194)
        ->and(array_keys($game['rounds']))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations']);

    foreach ($game['rounds'] as $round) {
        expect($round['score'])->toBe(0)->and($round['completed'])->toBeFalse();
    }
    expect(array_sum(array_column($game['rounds'], 'max')))->toBe(194);
});

it('finishes the game in progress when a new one starts', function () {
    $user = User::factory()->create();
    $first = startGame($user);
    $second = startGame($user);

    expect(Game::find($first['id'])->status->value)->toBe('finished')
        ->and(Game::find($first['id'])->finished_at)->not->toBeNull()
        ->and($user->games()->where('status', 'in_progress')->pluck('id')->all())->toBe([$second['id']]);
});

it('returns the current game, or 404 without one', function () {
    $this->actingAs(User::factory()->create());
    $this->getJson('/api/games/current')->assertNotFound();

    $game = startGame(auth()->user());
    $this->getJson('/api/games/current')->assertOk()->assertJsonPath('id', $game['id']);
});

it('keeps a game to its owner', function () {
    $game = startGame();
    $this->actingAs(User::factory()->create());

    $this->getJson("/api/games/{$game['id']}")->assertForbidden();
    play($game['id'], 'steps/next')->assertForbidden();
    play($game['id'], 'finish')->assertForbidden();
});

it('finishes on request and refuses moves afterwards', function () {
    $game = startGame();
    play($game['id'], 'steps/next')->assertOk();

    play($game['id'], 'finish')->assertOk()->assertJsonPath('status', 'finished');
    play($game['id'], 'steps/next')->assertConflict();
    $this->getJson('/api/games/current')->assertNotFound();
});

it('finishes on its own when all five rounds are done', function () {
    $game = startGame();
    $id = $game['id'];

    play($id, 'longest-word/stop')->assertOk();
    play($id, 'longest-word/submit', ['word' => null])->assertOk();
    play($id, 'connections/finish')->assertOk();
    foreach (range(0, 9) as $i) {
        play($id, 'quickfire/answer', ['index' => $i, 'option' => null])->assertOk();
    }
    setState($id, RoundType::Steps, ['step' => 7]);
    play($id, 'steps/give-up')->assertOk()->assertJsonPath('status', 'in_progress');
    $done = play($id, 'associations/give-up')->assertOk()->json();

    expect($done['status'])->toBe('finished')->and($done['finished_at'])->not->toBeNull()->and($done['total'])->toBe(0);
});

it('never sends an answer of an unrevealed round', function () {
    $game = startGame();
    $rounds = $game['rounds'];
    // An answer can also be visible text of another round (Antoine Griezmann is an Associations column and a
    // Connections item), so each round's answers are checked against that round and the game fields outside rounds.
    $outside = array_diff_key($game, ['rounds' => true]);
    $json = json_encode([$outside, $rounds['steps']], JSON_UNESCAPED_UNICODE);

    $steps = roundOf($game['id'], RoundType::Steps);
    $puzzle = App\Models\StepPuzzle::find($steps->content['puzzle_id']);
    expect($json)->not->toContain($puzzle->answer);
    foreach ($puzzle->aliases as $alias) {
        expect($json)->not->toContain('"'.$alias.'"');
    }

    $json = json_encode([$outside, $rounds['associations']], JSON_UNESCAPED_UNICODE);
    $assoc = App\Models\AssociationPuzzle::with('columns')->find(roundOf($game['id'], RoundType::Associations)->content['puzzle_id']);
    expect($json)->not->toContain($assoc->connection);
    foreach ($assoc->columns as $column) {
        expect($json)->not->toContain($column->solution);
        foreach ($column->aliases as $alias) {
            expect($json)->not->toContain('"'.$alias.'"');
        }
    }

    // Clue texts can also be Connections items, so unopened clues are checked by structure.
    expect($rounds['associations']['view']['fields'])->toBe([]);
    foreach ($rounds['associations']['view']['columns'] as $column) {
        expect($column['solution'])->toBeNull()->and($column['clues'])->toBeNull();
    }
    expect($rounds['steps']['view']['clues'])->toBe([$puzzle->clues[0]])->and($rounds['steps']['view']['answer'])->toBeNull();

    expect($rounds['quickfire']['view'])->not->toHaveKey('correct')
        ->and($rounds['quickfire']['view']['answers'])->toBe([])
        ->and(json_encode($game))->not->toContain('correct_option');

    expect($rounds['connections']['view']['solution'])->toBeNull();
    foreach ($rounds['connections']['view']['right'] as $right) {
        expect($right['id'])->toBeString()->toHaveLength(12)->and($right['linked'])->toBeNull();
    }

    expect($rounds['longest_word']['view']['bag'])->toBeNull()
        ->and($rounds['longest_word']['view']['computer_word'])->toBeNull();
});

it('lists finished games on the leaderboard and in the player history', function () {
    $alice = User::factory()->create(['name' => 'Alice']);
    $bob = User::factory()->create(['name' => 'Bob']);
    Game::factory()->for($alice)->create(['status' => 'finished', 'total_score' => 50, 'finished_at' => now()->subDay()]);
    Game::factory()->for($bob)->create(['status' => 'finished', 'total_score' => 120, 'finished_at' => now()]);
    Game::factory()->for($bob)->create(['status' => 'in_progress', 'total_score' => 190]);

    $this->actingAs($alice);
    $board = $this->getJson('/api/leaderboard')->assertOk()->json('data');
    expect(array_column($board, 'name'))->toBe(['Bob', 'Alice'])
        ->and(array_column($board, 'score'))->toBe([120, 50])
        ->and($board[0]['rank'])->toBe(1)
        ->and($board[0]['max'])->toBe(194);

    $mine = $this->getJson('/api/me/games')->assertOk()->json();
    expect($mine['data'])->toHaveCount(1)->and($mine['data'][0]['score'])->toBe(50)->and($mine['total'])->toBe(1);
});
