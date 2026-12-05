<?php

use App\Enums\Game;
use App\Models\Duel;
use App\Models\User;
use App\Versus\VersusService;
use Illuminate\Support\Carbon;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->versus = app(VersusService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

const DUEL_KEYS = ['id', 'game_id', 'status', 'started_at_ms', 'finish_deadline_at_ms', 'finished_at_ms', 'me', 'opponent', 'result'];
const SIDE_KEYS = ['id', 'name', 'total', 'finished', 'away_until_ms', 'rounds'];

it('answers the current state with no invite and no battle', function () {
    $response = $this->actingAs($this->a)->getJson('/api/versus/current')->assertOk();

    expect(array_keys($response->json()))->toBe(['invite', 'duel', 'now', 'heartbeat_ms'])
        ->and($response->json('invite'))->toBeNull()
        ->and($response->json('duel'))->toBeNull()
        ->and($response->json('heartbeat_ms'))->toBe(3000)
        ->and($response->json('now'))->toBeInt();
});

it('answers the pending invite of either player, and the running battle', function () {
    $this->presence->online($this->b->id);
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);

    $this->actingAs($this->a)->getJson('/api/versus/current')->assertOk()
        ->assertJsonPath('invite.id', $invite->id)->assertJsonPath('invite.role', 'challenger')->assertJsonPath('duel', null);
    $this->actingAs($this->b)->getJson('/api/versus/current')->assertOk()
        ->assertJsonPath('invite.id', $invite->id)->assertJsonPath('invite.role', 'opponent');

    $duel = $this->versus->accept($invite, $this->b);
    $response = $this->actingAs($this->b)->getJson('/api/versus/current')->assertOk();
    expect($response->json('invite'))->toBeNull()
        ->and(array_keys($response->json('duel')))->toBe(DUEL_KEYS)
        ->and($response->json('duel.id'))->toBe($duel->id)
        ->and($response->json('duel.game_id'))->toBe(duelPlayOf($duel, $this->b)->id)
        ->and($response->json('duel.me.id'))->toBe($this->b->id);
});

it('answers 404 No battle in progress for the battle endpoints without a battle', function () {
    $this->actingAs($this->a);

    foreach (['getJson' => ['/api/versus/current/duel', '/api/versus/current/game'], 'postJson' => ['/api/versus/current/forfeit']] as $method => $uris) {
        foreach ($uris as $uri) {
            $this->{$method}($uri)->assertNotFound()->assertExactJson(['message' => 'No battle in progress.']);
        }
    }
});

it('serves the state of the battle with the exact key sets and the clock', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 2);

    $response = $this->actingAs($this->b)->getJson('/api/versus/current/duel')->assertOk();
    $state = $response->json();

    expect(array_keys($state))->toBe([...DUEL_KEYS, 'now'])
        ->and(array_keys($state['me']))->toBe(SIDE_KEYS)
        ->and(array_keys($state['opponent']))->toBe(SIDE_KEYS)
        ->and(array_keys($state['opponent']['rounds']))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations'])
        ->and(array_keys($state['opponent']['rounds']['quickfire']))->toBe(['score', 'max', 'completed'])
        ->and($state['status'])->toBe('active')
        ->and($state['opponent']['total'])->toBe(20)
        ->and($state['opponent']['rounds']['quickfire'])->toBe(['score' => 20, 'max' => 100, 'completed' => false])
        ->and($state['opponent']['name'])->toBe('Ann Alpha')
        ->and($state['me']['total'])->toBe(0)
        ->and($state['started_at_ms'])->toBe($duel->fresh()->started_at->getTimestampMs())
        ->and($state['finish_deadline_at_ms'])->toBeNull()
        ->and($state['finished_at_ms'])->toBeNull()
        ->and($state['result'])->toBeNull();
});

it('serves the own game of the battle with mode versus and the battle state', function () {
    $duel = startDuel($this->a, $this->b);
    $play = duelPlayOf($duel, $this->a);

    $response = $this->actingAs($this->a)->getJson('/api/versus/current/game')->assertOk();

    expect($response->json('id'))->toBe($play->id)
        ->and($response->json('mode'))->toBe('versus')
        ->and($response->json('max'))->toBe(App\Game\Rounds\Rounds::maxTotal())
        ->and(array_keys($response->json('versus')))->toBe(DUEL_KEYS)
        ->and($response->json('versus.me.id'))->toBe($this->a->id)
        ->and(array_keys($response->json('rounds')))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations']);
    // The same play through the game route; solo and single plays have no versus block.
    $this->getJson("/api/games/{$play->id}")->assertOk()->assertJsonPath('mode', 'versus')->assertJsonStructure(['versus' => ['id']]);
    $solo = startGame($this->a);
    expect($solo)->not->toHaveKey('versus')->and($solo['mode'])->toBe('match');
    $single = startSingle('quickfire', $this->a);
    expect($single)->not->toHaveKey('versus');
});

it('plays a battle through the game routes', function () {
    $duel = startDuel($this->a, $this->b);
    $play = duelPlayOf($duel, $this->b);
    $this->actingAs($this->b);
    $puzzle = puzzlesOf($play->id, Game::Quickfire)[0];

    $response = play($play->id, 'quickfire/answer', ['index' => 0, 'option' => $puzzle->solution['answer_index']])->assertOk();

    expect($response->json('total'))->toBe(10)
        ->and($response->json('versus.me.total'))->toBe(10)
        ->and(duelPlayOf($duel, $this->a)->total_score)->toBe(0);
});

it('serves a finished battle with its result to both players', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 4);
    duelScore($duel, $this->b, 1);
    duelFinish($duel, $this->a);
    duelFinish($duel, $this->b);

    $mine = $this->actingAs($this->a)->getJson("/api/versus/duels/{$duel->id}")->assertOk()->json();
    $theirs = $this->actingAs($this->b)->getJson("/api/versus/duels/{$duel->id}")->assertOk()->json();

    expect($mine['status'])->toBe('finished')
        ->and($mine['result'])->toBe(['outcome' => 'win', 'reason' => 'completed', 'winner_id' => $this->a->id, 'forfeited_by' => null])
        ->and($theirs['result'])->toBe(['outcome' => 'loss', 'reason' => 'completed', 'winner_id' => $this->a->id, 'forfeited_by' => null])
        ->and($mine['finished_at_ms'])->toBeInt()
        ->and($mine['me']['finished'])->toBeTrue()
        ->and($theirs['opponent']['total'])->toBe(40)
        ->and($theirs['game_id'])->toBe(duelPlayOf($duel, $this->b)->id);
    // The result stays reachable only through the battle's id; current has none.
    $this->getJson('/api/versus/current')->assertOk()->assertJsonPath('duel', null);
    $this->getJson('/api/versus/current/duel')->assertNotFound();
});

it('lists the finished battles newest first, ten a page, with both totals and the outcome', function () {
    $first = startDuel($this->a, $this->b);
    duelScore($first, $this->a, 1);
    $this->versus->forfeit($this->a);
    $this->travel(5)->seconds();
    $second = startDuel($this->b, $this->a);
    duelScore($second, $this->a, 3);
    duelFinish($second, $this->a);
    duelFinish($second, $this->b);
    $third = startDuel($this->a, $this->b);

    $response = $this->actingAs($this->a)->getJson('/api/me/versus')->assertOk();
    $rows = $response->json('data');

    expect($response->json('per_page'))->toBe(10)
        ->and($response->json('total'))->toBe(2)
        ->and(array_column($rows, 'id'))->toBe([$second->id, $first->id])
        ->and(array_keys($rows[0]))->toBe(['id', 'opponent', 'my_total', 'opponent_total', 'outcome', 'reason', 'finished_at', 'rounds', 'rounds_max'])
        ->and($rows[0]['rounds'])->toBe(['longest_word' => 0, 'connections' => 0, 'quickfire' => 30, 'steps' => 0, 'associations' => 0])
        ->and($rows[0]['rounds_max'])->toBe(['longest_word' => 24, 'connections' => 16, 'quickfire' => 100, 'steps' => 20, 'associations' => 30])
        ->and($rows[0]['opponent'])->toBe(['id' => $this->b->id, 'name' => 'Ben Beta'])
        ->and($rows[0]['my_total'])->toBe(30)
        ->and($rows[0]['opponent_total'])->toBe(0)
        ->and($rows[0]['outcome'])->toBe('win')
        ->and($rows[0]['reason'])->toBe('completed')
        ->and($rows[1]['outcome'])->toBe('forfeit')
        ->and($rows[1]['reason'])->toBe('forfeit')
        ->and($rows[1]['my_total'])->toBe(10)
        ->and($rows[0]['finished_at'])->toBeString()
        ->and(array_column($this->actingAs($this->b)->getJson('/api/me/versus')->json('data'), 'outcome'))->toBe(['loss', 'win']);
    expect($third->fresh()->status->value)->toBe('active');
});

it('gives a history row the scores of the battle page', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 4);
    duelScore($duel, $this->b, 1);
    $this->actingAs($this->b);
    $answer = puzzleOf(duelPlayOf($duel, $this->b)->id, Game::StepByStep)->solution['answer']['text'];
    play(duelPlayOf($duel, $this->b)->id, 'steps/guess', ['guess' => $answer])->assertOk();
    duelFinish($duel, $this->a);
    duelFinish($duel, $this->b);

    foreach ([$this->a, $this->b] as $user) {
        $page = $this->actingAs($user)->getJson("/api/versus/duels/{$duel->id}")->assertOk()->json('me.rounds');
        $row = $this->getJson('/api/me/versus')->assertOk()->json('data.0');

        expect($row['rounds'])->toBe(array_map(fn (array $round) => $round['score'], $page))
            ->and($row['rounds_max'])->toBe(array_map(fn (array $round) => $round['max'], $page));
    }
    expect($this->actingAs($this->b)->getJson('/api/me/versus')->json('data.0.rounds.steps'))->toBe(20);
});

it('answers 409 This battle is over when the battle is declared between the lookup and the forfeit', function () {
    $duel = startDuel($this->a, $this->b);
    $stale = Duel::query()->findOrFail($duel->id);
    $this->versus->forfeit($this->b);

    expect(fn () => $this->versus->forfeitDuel($stale, $this->a))
        ->toThrow(App\Versus\VersusException::class, 'This battle is over.');
});

it('refuses every versus endpoint to a guest', function () {
    foreach ([
        ['getJson', '/api/versus/current'], ['getJson', '/api/versus/current/duel'], ['getJson', '/api/versus/current/game'],
        ['postJson', '/api/versus/current/forfeit'], ['getJson', '/api/versus/duels/1'], ['getJson', '/api/me/versus'],
        ['getJson', '/api/me/versus/stats'], ['postJson', '/api/versus/invites/1/accept'], ['postJson', '/api/versus/duels/1/rematch'],
    ] as [$method, $uri]) {
        $this->{$method}($uri)->assertUnauthorized();
    }
});
