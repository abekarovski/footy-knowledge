<?php

use App\Enums\Game;
use App\Events\Realtime\NotificationCreated;
use App\Models\PlayRound;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Queue;

/** Points the broadcast manager at the reverb driver with fixed credentials and registers the channels on it. */
function useReverbDriver(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => '123456',
    ]);
    // Channels were registered on the driver that was the default at boot (null in tests): register them again.
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
}

/** @return list<string> every leaf string of at least 5 characters in a secret or a solution */
function leafStrings(mixed $value): array
{
    $leaves = [];
    array_walk_recursive($value, function ($leaf) use (&$leaves): void {
        if (is_string($leaf) && mb_strlen($leaf) >= 5) {
            $leaves[] = $leaf;
        }
    });

    return $leaves;
}

describe('channel authorisation', function () {
    beforeEach(function () {
        useReverbDriver();
        $this->user = User::factory()->create();
    });

    it('signs the own private channel', function () {
        $id = $this->user->id;

        $response = $this->actingAs($this->user)
            ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$id}"])
            ->assertOk();

        expect($response->json('auth'))
            ->toBe('test-key:'.hash_hmac('sha256', "1234.5678:private-users.{$id}", 'test-secret'));
    });

    it('refuses the private channel of another user', function () {
        $other = User::factory()->create();

        $this->actingAs($this->user)
            ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$other->id}"])
            ->assertForbidden();
    });

    it('refuses a channel whose id is not a number instead of failing', function () {
        $this->actingAs($this->user)
            ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.abc'])
            ->assertForbidden();
    });

    it('refuses an id that only starts with the own id', function () {
        $this->actingAs($this->user)
            ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$this->user->id}x"])
            ->assertForbidden();
    });

    it('refuses a guest', function () {
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$this->user->id}"])
            ->assertForbidden();
    });

    it('is handled by Laravel, not by the SPA catch-all', function () {
        $response = $this->get('/broadcasting/auth')->assertForbidden();

        expect($response->getContent())->not->toContain('<div id="app">');
    });
});

describe('ping', function () {
    it('needs a logged-in user', function () {
        $this->postJson('/api/realtime/ping')->assertUnauthorized();
    });

    it('stores one test notification and queues its broadcast', function () {
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/realtime/ping')->assertStatus(202);

        $rows = $user->notifications()->get();
        expect($rows)->toHaveCount(1)
            ->and($rows[0]->type->value)->toBe('test')
            ->and($rows[0]->read_at)->toBeNull()
            ->and($rows[0]->payload()['text'])->toBe('Test notification: the live connection works.');

        Queue::assertPushed(
            BroadcastEvent::class,
            fn (BroadcastEvent $job) => $job->event instanceof NotificationCreated,
        );
        Queue::assertPushed(BroadcastEvent::class, 1);
        Queue::assertCount(1);
    });

    it('broadcasts on the private channel of the caller only', function () {
        Queue::fake();
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)->postJson('/api/realtime/ping')->assertStatus(202);

        $event = Queue::pushed(BroadcastEvent::class)->first()->event;
        expect($event->broadcastOn())->toEqual([new PrivateChannel('users.'.$user->id)])
            ->and($event->broadcastAs())->toBe('notification.created')
            ->and($other->notifications()->count())->toBe(0);
    });

    it('broadcasts the payload the list endpoint serves', function () {
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/realtime/ping')->assertStatus(202);

        $item = json_decode($this->getJson('/api/notifications')->assertOk()->getContent())->data[0];
        $payload = Queue::pushed(BroadcastEvent::class)->first()->event->broadcastWith();

        expect(array_keys($payload))->toBe(['id', 'type', 'text', 'data', 'actions', 'link', 'created_at', 'read_at'])
            ->and(json_encode($payload))->toBe(json_encode($item));
    });

    it('carries no game data in the payload', function () {
        seedContent();
        Queue::fake();
        $user = User::factory()->create();
        $game = startGame($user);

        $this->postJson('/api/realtime/ping')->assertStatus(202);

        $json = json_encode(Queue::pushed(BroadcastEvent::class)->first()->event->broadcastWith());
        $secrets = [];
        foreach (PlayRound::query()->where('play_id', $game['id'])->with('round')->get() as $playRound) {
            $secrets = [...$secrets, ...leafStrings($playRound->round->secret ?? [])];
        }
        foreach (Game::cases() as $case) {
            foreach (puzzlesOf($game['id'], $case) as $puzzle) {
                $secrets = [...$secrets, ...leafStrings($puzzle->solution)];
            }
        }

        expect($secrets)->not->toBeEmpty();
        foreach ($secrets as $secret) {
            expect(mb_stripos($json, $secret))->toBeFalse();
        }
        expect($json)->not->toContain('secret')->not->toContain('solution');
    });

    it('is throttled to 10 a minute', function () {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/realtime/ping')->assertStatus(202);
        }
        $this->postJson('/api/realtime/ping')->assertStatus(429);
    });
});

describe('page shell', function () {
    it('exposes the app key and the client port, never the secret', function () {
        config([
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.client_port' => 40037,
        ]);

        $this->get('/')->assertOk()
            ->assertSee('<meta name="reverb-key" content="test-key">', false)
            ->assertSee('<meta name="reverb-port" content="40037">', false)
            ->assertDontSee('test-secret');
    });

    it('has no metas without a key or a port', function () {
        config([
            'broadcasting.connections.reverb.key' => '',
            'broadcasting.connections.reverb.client_port' => null,
        ]);

        $this->get('/')->assertOk()
            ->assertDontSee('reverb-key')
            ->assertDontSee('reverb-port');
    });
});

it('lets Reverb accept only the host of APP_URL', function () {
    $origins = config('reverb.apps.apps.0.allowed_origins');

    expect($origins)->toBe([(string) parse_url((string) config('app.url'), PHP_URL_HOST)])
        ->and($origins)->not->toContain('*');
});
