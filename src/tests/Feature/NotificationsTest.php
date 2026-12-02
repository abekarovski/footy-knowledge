<?php

use App\Enums\NotificationType;
use App\Events\Realtime\NotificationCreated;
use App\Events\Realtime\NotificationUpdated;
use App\Models\Notification;
use App\Models\User;
use App\Notifications\Notifier;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->notifier = app(Notifier::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('refuses a guest on both endpoints', function () {
    $this->getJson('/api/notifications')->assertUnauthorized();
    $this->postJson('/api/notifications/read')->assertUnauthorized();
});

it('lists only the notifications of the caller', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $mine = $this->notifier->send($a, NotificationType::Test);
    $this->notifier->send($b, NotificationType::Test);
    $this->notifier->send($b, NotificationType::Test);

    $response = $this->actingAs($a)->getJson('/api/notifications')->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe([$mine->id])
        ->and($response->json('unread'))->toBe(1);
});

it('lists the newest 50 first with the unread count', function () {
    $user = User::factory()->create();
    Queue::fake();
    for ($i = 0; $i < 55; $i++) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00')->addSeconds($i));
        $this->notifier->send($user, NotificationType::Test);
    }

    $response = $this->actingAs($user)->getJson('/api/notifications')->assertOk();
    $times = array_column($response->json('data'), 'created_at');

    expect($times)->toHaveCount(50)
        ->and($times)->toBe(collect($times)->sortDesc()->values()->all())
        ->and($response->json('unread'))->toBe(50);
});

it('serves each item as id, type, text, data, created_at and read_at', function () {
    $user = User::factory()->create();
    $this->notifier->send($user, NotificationType::Test);

    $response = $this->actingAs($user)->getJson('/api/notifications')->assertOk();

    expect(array_keys($response->json('data.0')))->toBe(['id', 'type', 'text', 'data', 'created_at', 'read_at'])
        ->and($response->json('data.0.type'))->toBe('test')
        ->and($response->json('data.0.text'))->toBe('Test notification: the live connection works.')
        ->and($response->json('data.0.read_at'))->toBeNull()
        ->and($response->getContent())->toContain('"data":{}');
});

it('marks the notifications of the caller read', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $this->notifier->send($a, NotificationType::Test);
    $this->notifier->send($a, NotificationType::Test);
    $theirs = $this->notifier->send($b, NotificationType::Test);

    $response = $this->actingAs($a)->postJson('/api/notifications/read')->assertOk();

    expect($response->json('unread'))->toBe(0)
        ->and($response->json('data'))->toHaveCount(2)
        ->and(array_filter(array_column($response->json('data'), 'read_at')))->toHaveCount(2)
        ->and($theirs->fresh()->read_at)->toBeNull();

    $again = $this->getJson('/api/notifications')->assertOk();
    expect($again->json('unread'))->toBe(0)
        ->and(array_filter(array_column($again->json('data'), 'read_at')))->toHaveCount(2);
});

it('marks only the unread rows of that player read and broadcasts nothing', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $already = $this->notifier->send($a, NotificationType::Test);
    $already->forceFill(['read_at' => '2026-01-01 10:00:00'])->save();
    $unread = $this->notifier->send($a, NotificationType::Test);
    $theirs = $this->notifier->send($b, NotificationType::Test);
    Event::fake([NotificationCreated::class, NotificationUpdated::class]);

    $this->notifier->markAllRead($a);

    expect($unread->fresh()->read_at)->not->toBeNull()
        ->and($already->fresh()->read_at->toDateTimeString())->toBe('2026-01-01 10:00:00')
        ->and($theirs->fresh()->read_at)->toBeNull();
    Event::assertNothingDispatched();
});

it('keeps only the newest 50 rows of a player', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    Queue::fake();
    $first = null;
    for ($i = 0; $i < 50; $i++) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00')->addSeconds($i));
        $n = $this->notifier->send($a, NotificationType::Test);
        $first ??= $n;
    }
    for ($i = 0; $i < 3; $i++) {
        $this->notifier->send($b, NotificationType::Test);
    }

    Carbon::setTestNow(Carbon::parse('2026-12-01 11:00:00'));
    $newest = $this->notifier->send($a, NotificationType::Test);

    expect($a->notifications()->count())->toBe(50)
        ->and(Notification::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and(Notification::query()->whereKey($newest->id)->exists())->toBeTrue()
        ->and($b->notifications()->count())->toBe(3);
});

it('locks the player row before it writes the notification', function () {
    $user = User::factory()->create();
    Queue::fake();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $this->notifier->send($user, NotificationType::Test);

    $lock = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from `users`') && str_ends_with($sql, 'for update'));
    $insert = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'insert into `notifications`'));

    expect($lock)->not->toBeFalse()
        ->and($insert)->not->toBeFalse()
        ->and($lock)->toBeLessThan($insert);
});

it('prunes only rows older than the 50th newest, by created_at and then id', function () {
    $user = User::factory()->create();
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
    // 6 rows older than the rest, 49 rows sharing one created_at: with the new row they are the newest 50.
    $ids = [];
    for ($i = 0; $i < 6; $i++) {
        $ids['old'][] = $user->notifications()->create([
            'type' => NotificationType::Test, 'data' => [], 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ])->id;
    }
    for ($i = 0; $i < 49; $i++) {
        $ids['same'][] = $user->notifications()->create([
            'type' => NotificationType::Test, 'data' => [], 'created_at' => '2026-12-01 09:30:00', 'updated_at' => '2026-12-01 09:30:00',
        ])->id;
    }

    $new = $this->notifier->send($user, NotificationType::Test);

    expect($user->notifications()->count())->toBe(Notifier::KEEP)
        ->and(Notification::query()->whereIn('id', $ids['old'])->exists())->toBeFalse()
        ->and(Notification::query()->whereIn('id', $ids['same'])->count())->toBe(49)
        ->and(Notification::query()->whereKey($new->id)->exists())->toBeTrue();
});

it('breaks a created_at tie by id and keeps the highest ids', function () {
    $user = User::factory()->create();
    Queue::fake();
    for ($i = 0; $i < 60; $i++) {
        $user->notifications()->create([
            'type' => NotificationType::Test, 'data' => [], 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ]);
    }

    $expected = Notification::query()->orderByDesc('id')->limit(Notifier::KEEP - 1)->pluck('id')->all();

    Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
    $new = $this->notifier->send($user, NotificationType::Test);

    $kept = Notification::query()->pluck('id')->all();

    expect($kept)->toHaveCount(Notifier::KEEP)
        ->and($kept)->toContain($new->id)
        ->and($kept)->toEqualCanonicalizing([...$expected, $new->id]);
});

it('broadcasts after the outer commit and not at all on a rollback', function () {
    Queue::fake();
    $user = User::factory()->create();

    DB::transaction(fn () => $this->notifier->send($user, NotificationType::Test));
    Queue::assertPushed(BroadcastEvent::class, 1);

    try {
        DB::transaction(function () use ($user): void {
            $this->notifier->send($user, NotificationType::Test);
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Queue::assertPushed(BroadcastEvent::class, 1);
    expect($user->notifications()->count())->toBe(1);
});

it('merges data into a notification, keeps read_at and broadcasts an update', function () {
    Queue::fake();
    $user = User::factory()->create();
    $n = $this->notifier->send($user, NotificationType::Test);
    $n->markAsRead();
    $readAt = $n->fresh()->read_at;

    $this->notifier->update($n, ['k' => 'v']);

    $fresh = $n->fresh();
    expect($fresh->data)->toBe(['k' => 'v'])
        ->and($fresh->read_at->equalTo($readAt))->toBeTrue();

    $event = Queue::pushed(BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof NotificationUpdated)
        ->first()->event;
    expect($event->broadcastAs())->toBe('notification.updated')
        ->and($event->broadcastOn())->toEqual([new PrivateChannel('users.'.$user->id)])
        ->and($event->broadcastWith()['id'])->toBe($n->id);
});

it('carries no solution or secret of a game', function () {
    seedContent();
    $user = User::factory()->create();
    startGame($user);
    $this->notifier->send($user, NotificationType::Test);

    $content = $this->getJson('/api/notifications')->assertOk()->getContent();

    expect($content)->not->toContain('secret')->not->toContain('solution');
});

it('runs no name query when no type names a user', function () {
    $user = User::factory()->create();
    Queue::fake();
    $this->notifier->send($user, NotificationType::Test);
    $this->notifier->send($user, NotificationType::Test);
    $rows = $user->notifications()->get();

    DB::enableQueryLog();
    $payloads = Notification::payloads($rows);
    $users = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `users`'));
    DB::disableQueryLog();

    expect($payloads)->toHaveCount(2)
        ->and($payloads[0]['text'])->toBe('Test notification: the live connection works.')
        ->and($users)->toBeEmpty()
        ->and(Notification::payloads([]))->toBe([]);
});

it('forgets only that player\'s rows of that type whose data key holds the value, and broadcasts nothing', function () {
    Queue::fake();
    $a = User::factory()->create();
    $b = User::factory()->create();
    $match = $this->notifier->send($a, NotificationType::FriendRequest, ['request_id' => 5, 'user_id' => $b->id]);
    $otherRequest = $this->notifier->send($a, NotificationType::FriendRequest, ['request_id' => 6, 'user_id' => $b->id]);
    $otherType = $this->notifier->send($a, NotificationType::FriendAccepted, ['request_id' => 5, 'user_id' => $b->id]);
    $test = $this->notifier->send($a, NotificationType::Test);
    $otherPlayer = $this->notifier->send($b, NotificationType::FriendRequest, ['request_id' => 5, 'user_id' => $a->id]);
    Queue::assertPushed(BroadcastEvent::class, 5);

    expect($this->notifier->forget($a, NotificationType::FriendRequest, 'request_id', 5))->toBe(1)
        ->and(Notification::query()->find($match->id))->toBeNull()
        ->and(Notification::query()->pluck('id')->all())
        ->toEqualCanonicalizing([$otherRequest->id, $otherType->id, $test->id, $otherPlayer->id])
        // Nothing left to match; a value of another id deletes nothing.
        ->and($this->notifier->forget($a, NotificationType::FriendRequest, 'request_id', 5))->toBe(0)
        ->and($this->notifier->forget($a, NotificationType::FriendRequest, 'request_id', 7))->toBe(0);
    Queue::assertPushed(BroadcastEvent::class, 5);
});

it('forgets a row whose stored int matches a string value', function () {
    $a = User::factory()->create();
    $this->notifier->send($a, NotificationType::FriendRequest, ['request_id' => 6, 'user_id' => 9]);

    expect($this->notifier->forget($a, NotificationType::FriendRequest, 'request_id', '6'))->toBe(1)
        ->and($a->notifications()->count())->toBe(0);
});
