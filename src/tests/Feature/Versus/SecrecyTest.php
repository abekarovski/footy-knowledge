<?php

use App\Enums\Game;
use App\Events\Realtime\VersusDuelChanged;
use App\Events\Realtime\VersusInviteChanged;
use App\Models\Notification;
use App\Models\Round;
use App\Models\User;
use App\Versus\VersusService;
use Illuminate\Support\Facades\Event;

/**
 * Every key of a decoded JSON value, at any depth.
 *
 * @return list<string>
 */
function jsonKeys(mixed $value): array
{
    $keys = [];
    foreach (is_array($value) ? $value : [] as $key => $item) {
        if (is_string($key)) {
            $keys[] = $key;
        }
        array_push($keys, ...jsonKeys($item));
    }

    return $keys;
}

/** Keys that carry an answer, a guess or a round state: no versus payload has them. */
const VERSUS_FORBIDDEN_KEYS = ['secret', 'solution', 'state', 'payload', 'guesses', 'guess', 'answer', 'answers', 'best_word', 'seed_word', 'tokens', 'answer_index', 'letters', 'word'];

it('never sends an answer, a guess or a round state to the opponent', function () {
    seedContent();
    $a = User::factory()->create(['name' => 'Ann Alpha']);
    $b = User::factory()->create(['name' => 'Ben Beta']);
    $versus = app(VersusService::class);
    Event::fake([VersusDuelChanged::class, VersusInviteChanged::class]);
    $this->presence->online($b->id);

    $invite = $versus->challenge($a, (string) $b->id);
    $duel = $versus->accept($invite, $b);
    $playA = duelPlayOf($duel, $a);
    $playB = duelPlayOf($duel, $b);
    $setId = $duel->round_set_id;

    // B plays: a distinctive guess in Step by Step, a Quickfire answer, Longest Word stopped.
    $this->actingAs($b);
    play($playB->id, 'steps/guess', ['guess' => 'Zebrafinch Uniqueguess'])->assertOk();
    play($playB->id, 'quickfire/answer', ['index' => 0, 'option' => puzzlesOf($playB->id, Game::Quickfire)[0]->solution['answer_index']])->assertOk();
    play($playB->id, 'longest-word/stop')->assertOk();

    // Everything A can read.
    $this->actingAs($a);
    $responses = [
        'current' => $this->getJson('/api/versus/current')->assertOk()->json(),
        'duel' => $this->getJson('/api/versus/current/duel')->assertOk()->json(),
        'show' => $this->getJson("/api/versus/duels/{$duel->id}")->assertOk()->json(),
        'game' => $this->getJson('/api/versus/current/game')->assertOk()->json(),
        'play' => $this->getJson("/api/games/{$playA->id}")->assertOk()->json(),
        'history' => $this->getJson('/api/me/versus')->assertOk()->json(),
        'history_opponent' => $this->getJson("/api/me/versus?opponent={$b->id}")->assertOk()->json(),
    ];
    $payloads = [];
    Event::assertDispatched(VersusDuelChanged::class, function (VersusDuelChanged $e) use (&$payloads) {
        $payloads[] = ['user' => $e->userId, 'body' => $e->broadcastWith()];

        return true;
    });
    Event::assertDispatched(VersusInviteChanged::class, function (VersusInviteChanged $e) use (&$payloads) {
        $payloads[] = ['user' => $e->userId, 'body' => $e->broadcastWith()];

        return true;
    });
    $notification = Notification::query()->sole()->payload();

    expect($payloads)->not->toBeEmpty();

    // The state of the opponent in a response or event: names, totals, per-round scores and progress only.
    $opponentViews = [$responses['duel'], $responses['show'], $responses['current']['duel'], $responses['game']['versus'], $responses['play']['versus']];
    foreach ($payloads as $item) {
        if (isset($item['body']['me']) && $item['user'] === $a->id) {
            $opponentViews[] = $item['body'];
        }
    }
    foreach ($opponentViews as $view) {
        expect(array_keys($view['opponent']))->toBe(['id', 'name', 'total', 'finished', 'away_until_ms', 'rounds'])
            ->and(array_keys($view['opponent']['rounds']))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations']);
        foreach ($view['opponent']['rounds'] as $round) {
            expect(array_keys($round))->toBe(['score', 'max', 'completed']);
        }
    }

    // No answer-bearing key and no text of the opponent's anywhere in what the versus endpoints and events send.
    $versusOnly = [$responses['current'], $responses['duel'], $responses['show'], $responses['game']['versus'], $responses['play']['versus'], $responses['history'], $responses['history_opponent'], $payloads, $notification];
    foreach ($versusOnly as $value) {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        expect(array_intersect(jsonKeys($value), VERSUS_FORBIDDEN_KEYS))->toBe([])
            ->and($json)->not->toContain('Zebrafinch')->not->toContain('seed_word')->not->toContain('best_word')->not->toContain('answer_index');
    }

    // The own game (GameResource) is the player's own: it holds no word of the opponent and no secret.
    $gameJson = json_encode([$responses['game'], $responses['play']], JSON_UNESCAPED_UNICODE);
    expect($gameJson)->not->toContain('Zebrafinch')
        ->and($gameJson)->not->toContain('seed_word')
        ->and($gameJson)->not->toContain('best_word')
        ->and($gameJson)->not->toContain('answer_index')
        ->and($responses['game']['rounds']['quickfire']['view'])->not->toHaveKey('correct');

    // The secret of the round never serialises.
    $round = Round::query()->where('round_set_id', $setId)->where('game', Game::LongestWord)->sole();
    expect($round->secret)->toHaveKey('seed_word')
        ->and(json_encode($round->toArray()))->not->toContain('seed_word');
});

it('sends only scores, maxima and outcomes of a finished battle to the history and my stats', function () {
    seedContent();
    $a = User::factory()->create(['name' => 'Ann Alpha']);
    $b = User::factory()->create(['name' => 'Ben Beta']);
    $duel = startDuel($a, $b);
    $this->actingAs($b);
    play(duelPlayOf($duel, $b)->id, 'steps/guess', ['guess' => 'Zebrafinch Uniqueguess'])->assertOk();
    duelScore($duel, $b, 1);
    duelFinish($duel, $a);
    duelFinish($duel, $b);

    $this->actingAs($a);
    foreach (['/api/me/versus', "/api/me/versus?opponent={$b->id}"] as $uri) {
        $body = $this->getJson($uri)->assertOk()->json();

        expect(array_intersect(jsonKeys($body), VERSUS_FORBIDDEN_KEYS))->toBe([])
            ->and(json_encode($body, JSON_UNESCAPED_UNICODE))->not->toContain('Zebrafinch')
            ->and($body['data'])->toHaveCount(1);
        foreach ($body['data'] as $row) {
            expect($row['rounds'])->toHaveCount(5)->each->toBeInt()
                ->and($row['rounds_max'])->toHaveCount(5)->each->toBeInt();
        }
    }

    // per_game.<key>.guesses of my stats is a count, so the key list does not apply there.
    $stats = $this->getJson('/api/me/stats')->assertOk()->json();
    expect(json_encode($stats, JSON_UNESCAPED_UNICODE))->not->toContain('Zebrafinch')
        ->and($stats['form'])->toBe(['loss']);
});

it('sends the invite state and the bell entry with ids, names and times only', function () {
    $a = User::factory()->create(['name' => 'Ann Alpha']);
    $b = User::factory()->create(['name' => 'Ben Beta']);
    $this->presence->online($b->id);
    Event::fake([VersusInviteChanged::class]);

    app(VersusService::class)->challenge($a, (string) $b->id);

    Event::assertDispatched(VersusInviteChanged::class, function (VersusInviteChanged $e) {
        expect(array_keys($e->broadcastWith()))->toBe(['id', 'status', 'role', 'challenger', 'opponent', 'expires_at_ms', 'duel_id'])
            ->and(array_keys($e->broadcastWith()['challenger']))->toBe(['id', 'name'])
            ->and(array_keys($e->broadcastWith()['opponent']))->toBe(['id', 'name']);

        return true;
    });
    $payload = Notification::query()->sole()->payload();
    expect(array_keys($payload))->toBe(['id', 'type', 'text', 'data', 'actions', 'link', 'created_at', 'read_at'])
        ->and(array_keys((array) $payload['data']))->toBe(['invite_id', 'challenger_id', 'outcome'])
        ->and($payload['actions'])->toBe(['accept', 'decline'])
        ->and($payload['link'])->toBe('/versus');
});
