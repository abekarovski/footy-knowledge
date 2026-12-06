<?php

use App\Enums\Game;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    seedContent();
    $this->player = User::factory()->create();
});

/** The hook's entry for one play: its Step by Step puzzle's pack key and first clue. */
function devStepsEntry(int $playId): array
{
    $puzzle = puzzleOf($playId, Game::StepByStep);

    return [
        'game_id' => $playId,
        'key' => $puzzle->label,
        'clue' => $puzzle->content['steps'][0],
    ];
}

function devSteps(User $player): TestResponse
{
    return test()->actingAs($player)->getJson('/api/dev/steps');
}

it('is not there outside a local environment', function (string $environment) {
    startGame($this->player);
    $this->app['env'] = $environment;

    devSteps($this->player)->assertNotFound()->assertJsonMissingPath('data');
})->with(['testing', 'staging', 'production']);

it('gives the play id, the pack key and the first clue of the caller\'s play, in a local environment', function () {
    $id = startGame($this->player)['id'];
    // A newer play without a Step by Step round is not listed.
    startSingle('quickfire', $this->player);
    $this->app['env'] = 'local';

    $response = devSteps($this->player)->assertOk();

    expect($response->json())->toBe(['data' => [devStepsEntry($id)]])
        ->and($response->json('data.0.key'))->toBeString()->not->toBeEmpty();
});

it('holds nothing of the solution', function () {
    $id = startGame($this->player)['id'];
    $this->app['env'] = 'local';

    $response = devSteps($this->player)->assertOk();

    expect(array_keys($response->json('data.0')))->toBe(['game_id', 'key', 'clue'])
        ->and($response->json('data.0.clue'))->toBe(puzzleOf($id, Game::StepByStep)->content['steps'][0]);
});

it('lists the caller\'s 10 newest plays with a Step by Step round, of any mode, newest first', function () {
    $match = startGame($this->player)['id'];
    $singles = array_map(fn () => startSingle('steps', $this->player)['id'], range(1, 9));
    $duel = startDuel($this->player, User::factory()->create());
    $battle = duelPlayOf($duel, $this->player)->id;
    $this->app['env'] = 'local';

    $response = devSteps($this->player)->assertOk();

    // Eleven plays: the match, the oldest, drops out; the opponent's play of the battle is not the caller's.
    expect(array_column($response->json('data'), 'game_id'))
        ->toBe([$battle, ...array_reverse($singles)])
        ->not->toContain($match)
        ->and($response->json('data.0'))->toBe(devStepsEntry($battle));
});

it('gives only the caller\'s own plays', function () {
    $mine = startGame($this->player)['id'];
    $other = User::factory()->create();
    $theirs = [startGame($other)['id'], startSingle('steps', $other)['id']];
    $this->app['env'] = 'local';

    expect(array_column(devSteps($this->player)->assertOk()->json('data'), 'game_id'))->toBe([$mine])
        ->and(array_column(devSteps($other)->assertOk()->json('data'), 'game_id'))->toBe(array_reverse($theirs))
        ->and(devSteps(User::factory()->create())->assertOk()->json())->toBe(['data' => []]);
});

it('needs a signed-in player', function () {
    $this->app['env'] = 'local';

    $this->getJson('/api/dev/steps')->assertUnauthorized()->assertJsonMissingPath('data');
});
