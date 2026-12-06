<?php

use App\Enums\Game;
use App\Models\ContentReport;
use App\Models\FriendRequest;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

beforeEach(function () {
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    $this->guest = User::factory()->guest()->create();
});

it('refuses a guest on every account-only route', function (string $method, string $uri, array $body = []) {
    $this->actingAs($this->guest)->json($method, $uri, $body)
        ->assertForbidden()
        ->assertExactJson(['message' => 'Sign up to use this.']);
})->with([
    ['PUT', '/api/account/name', ['name' => 'Gus']],
    ['PUT', '/api/account/email', ['email' => 'gus@example.com']],
    ['PUT', '/api/account/password', ['password' => 'secret123', 'password_confirmation' => 'secret123']],
    ['POST', '/api/account/logout-other-devices'],
    ['GET', '/api/account/google'],
    ['POST', '/api/account/google-link'],
    ['DELETE', '/api/account'],
    ['GET', '/api/friends'],
    ['DELETE', '/api/friends/1'],
    ['GET', '/api/friends/1/stats'],
    ['GET', '/api/friends/requests'],
    ['GET', '/api/friends/requests/count'],
    ['POST', '/api/friends/requests', ['email' => 'ana@example.com']],
    ['POST', '/api/friends/requests/1/accept'],
    ['GET', '/api/notifications'],
    ['POST', '/api/notifications/read'],
    ['DELETE', '/api/notifications/abc'],
    ['DELETE', '/api/notifications'],
    ['POST', '/api/realtime/ping'],
    ['GET', '/api/me/versus'],
    ['GET', '/api/me/versus/stats'],
    ['POST', '/api/versus/invites', ['player' => '1']],
    ['GET', '/api/versus/current'],
    ['GET', '/api/versus/current/duel'],
    ['GET', '/api/versus/current/game'],
    ['POST', '/api/versus/current/forfeit'],
    ['POST', '/api/versus/heartbeat'],
]);

it('refuses a guest the routes of an existing battle', function () {
    $duel = startDuel(User::factory()->create(), User::factory()->create());
    $this->actingAs($this->guest);

    foreach ([
        $this->getJson("/api/versus/duels/{$duel->id}"),
        $this->postJson("/api/versus/duels/{$duel->id}/rematch"),
        $this->postJson("/api/dev/versus/duels/{$duel->id}/expire", ['timer' => 'finish']),
    ] as $response) {
        $response->assertForbidden()->assertExactJson(['message' => 'Sign up to use this.']);
    }
});

it('keeps the guest row as it was after a refused account call', function () {
    $this->actingAs($this->guest)->putJson('/api/account/name', ['name' => 'Gus'])->assertForbidden();
    $this->deleteJson('/api/account')->assertForbidden();

    $row = User::query()->findOrFail($this->guest->id);
    expect($row->name)->toBe('')->and($row->guest)->toBeTrue();
});

it('refuses a guest report on its own game and stores nothing', function () {
    seedContent();
    $game = startGame($this->guest);

    play($game['id'], 'report', ['round' => 'steps', 'target' => 'round', 'note' => 'The answer is wrong.'])
        ->assertForbidden()
        ->assertExactJson(['message' => 'Sign up to use this.']);

    expect(ContentReport::query()->count())->toBe(0);
});

it('lets a guest play a match and single plays and read its own results', function () {
    seedContent();
    $this->actingAs($this->guest);

    $game = $this->postJson('/api/games')->assertCreated()->json();
    $this->getJson('/api/games/current')->assertOk()->assertJsonPath('id', $game['id']);
    $this->getJson("/api/games/{$game['id']}")->assertOk();
    play($game['id'], 'steps/next')->assertOk();
    play($game['id'], 'finish')->assertOk()->assertJsonPath('status', 'finished');
    $this->postJson('/api/single-games', ['game' => 'quickfire'])->assertCreated();
    $this->getJson('/api/single-games/quickfire/current')->assertOk();
    $this->getJson('/api/single-games/quickfire')->assertOk();
    $this->getJson('/api/single-games/quickfire/leaderboard')->assertOk();
    $this->getJson('/api/leaderboard')->assertOk();
    $this->getJson('/api/me/games')->assertOk()->assertJsonPath('total', 1);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 1);
});

it('answers 401 without any session', function () {
    $this->getJson('/api/games/current')->assertUnauthorized();
});

it('keeps a guest game from other players', function () {
    seedContent();
    $game = startGame($this->guest);

    $this->actingAs(User::factory()->guest()->create());
    $this->getJson("/api/games/{$game['id']}")->assertForbidden();
    play($game['id'], 'finish')->assertForbidden();
});

it('refuses a guest its private channel', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => '123456',
    ]);
    // Channels were registered on the driver that was the default at boot (null in tests): register them again.
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');

    $this->actingAs($this->guest)
        ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$this->guest->id}"])
        ->assertForbidden();

    $account = User::factory()->create();
    $this->actingAs($account)
        ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$account->id}"])
        ->assertOk();
});

it('never finds a guest by its id', function () {
    $account = User::factory()->create();

    $this->actingAs($account)->postJson('/api/friends/requests', ['user_id' => $this->guest->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'No player matches that email or id.']);
    $this->postJson('/api/versus/invites', ['player' => (string) $this->guest->id])
        ->assertNotFound()
        ->assertExactJson(['message' => 'No player found.']);

    expect(FriendRequest::query()->count())->toBe(0);
});

it('sends a guest no answer before it is revealed', function () {
    seedContent();
    $game = startGame($this->guest);

    $current = $this->getJson('/api/games/current')->assertOk()->getContent();
    $finished = play($game['id'], 'finish')->assertOk()->getContent();

    $secret = playRoundOf($game['id'], Game::LongestWord)->round->secret;
    foreach ([(string) json_encode($game), $current, $finished] as $body) {
        expect($body)->not->toContain('"solution":{')
            ->and($body)->not->toContain('"secret"')
            ->and($body)->not->toContain('answer_index')
            ->and($body)->not->toContain('seed_word')
            ->and($body)->not->toContain('best_word')
            ->and($body)->not->toContain('"'.$secret['seed_word'].'"');
    }
});
