<?php

use App\Enums\Game;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    seedContent();
    $this->player = User::factory()->create();
});

/** The hook's entry for one play: its Connections puzzle's title and the pairs as texts, in solution order. */
function devConnectionsEntry(int $playId): array
{
    $puzzle = puzzleOf($playId, Game::Connections);

    return [
        'game_id' => $playId,
        'title' => $puzzle->content['title'],
        'pairs' => array_map(fn (array $pair) => [$pair['left']['text'], $pair['right']['text']], $puzzle->solution['pairs']),
    ];
}

function devConnections(User $player): TestResponse
{
    return test()->actingAs($player)->getJson('/api/dev/connections');
}

it('is not there outside a local environment', function (string $environment) {
    startGame($this->player);
    $this->app['env'] = $environment;

    devConnections($this->player)->assertNotFound()->assertJsonMissingPath('data');
})->with(['testing', 'staging', 'production']);

it('gives the title and the pairs in solution order of the caller\'s play, in a local environment', function () {
    $id = startGame($this->player)['id'];
    // A newer play without a Connections round is not listed.
    startSingle('quickfire', $this->player);
    $this->app['env'] = 'local';

    $response = devConnections($this->player)->assertOk();

    // toBe, not assertExactJson: that one sorts lists, and the order of the pairs is part of the answer.
    expect($response->json())->toBe(['data' => [devConnectionsEntry($id)]]);
});

it('lists the caller\'s 10 newest plays with a Connections round, of any mode, newest first', function () {
    $match = startGame($this->player)['id'];
    $singles = array_map(fn () => startSingle('connections', $this->player)['id'], range(1, 9));
    $duel = startDuel($this->player, User::factory()->create());
    $battle = duelPlayOf($duel, $this->player)->id;
    $this->app['env'] = 'local';

    $response = devConnections($this->player)->assertOk();

    // Eleven plays: the match, the oldest, drops out; the opponent's play of the battle is not the caller's.
    expect(array_column($response->json('data'), 'game_id'))
        ->toBe([$battle, ...array_reverse($singles)])
        ->not->toContain($match)
        ->and($response->json('data.0'))->toBe(devConnectionsEntry($battle));
});

it('gives only the caller\'s own plays', function () {
    $mine = startGame($this->player)['id'];
    $other = User::factory()->create();
    $theirs = [startGame($other)['id'], startSingle('connections', $other)['id']];
    $this->app['env'] = 'local';

    expect(array_column(devConnections($this->player)->assertOk()->json('data'), 'game_id'))->toBe([$mine])
        ->and(array_column(devConnections($other)->assertOk()->json('data'), 'game_id'))->toBe(array_reverse($theirs))
        ->and(devConnections(User::factory()->create())->assertOk()->json())->toBe(['data' => []]);
});

it('needs a signed-in player', function () {
    $this->app['env'] = 'local';

    $this->getJson('/api/dev/connections')->assertUnauthorized()->assertJsonMissingPath('data');
});
