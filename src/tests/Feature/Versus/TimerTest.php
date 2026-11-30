<?php

use App\Enums\DuelInviteStatus;
use App\Events\Realtime\VersusInviteChanged;
use App\Jobs\Versus\ExpireInvite;
use App\Models\User;
use App\Versus\VersusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->presence->online($this->b->id);
    $this->versus = app(VersusService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('queues the expiry of an invite for its deadline', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00.700'));

    $invite = $this->versus->challenge($this->a, (string) $this->b->id);

    Queue::assertPushed(ExpireInvite::class, fn (ExpireInvite $job) => $job->inviteId === $invite->id
        && Carbon::parse($job->delay)->toDateTimeString() === '2026-12-02 10:00:15');
    expect($invite->expires_at->toDateTimeString())->toBe('2026-12-02 10:00:15');
});

it('leaves a new invite pending when the sync queue runs the expiry job at once', function () {
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);

    expect($invite->fresh()->status)->toBe(DuelInviteStatus::Pending);
});

it('releases the expiry job before the deadline and expires the invite after it', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);
    Event::fake([VersusInviteChanged::class]);

    $this->travel(10)->seconds();
    $early = runJob(new ExpireInvite($invite->id));
    expect(releasedFor($early))->toBe(5)
        ->and($invite->fresh()->status)->toBe(DuelInviteStatus::Pending);
    Event::assertNothingDispatched();

    $this->travel(5)->seconds();
    $due = runJob(new ExpireInvite($invite->id));

    expect(releasedFor($due))->toBeNull()
        ->and($invite->fresh()->status)->toBe(DuelInviteStatus::Expired)
        ->and($invite->fresh()->answered_at)->not->toBeNull();
    Event::assertDispatchedTimes(VersusInviteChanged::class, 2);
    Event::assertDispatched(VersusInviteChanged::class, fn ($e) => $e->userId === $this->a->id && $e->broadcastWith()['status'] === 'expired');
    Event::assertDispatched(VersusInviteChanged::class, fn ($e) => $e->userId === $this->b->id && $e->broadcastWith()['status'] === 'expired');
});

it('does nothing when the invite is already settled', function (string $how) {
    seedContent();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);
    match ($how) {
        'decline' => $this->versus->decline($invite, $this->b),
        'cancel' => $this->versus->cancel($invite, $this->a),
        'accept' => $this->versus->accept($invite, $this->b),
    };
    $status = $invite->fresh()->status;
    $this->travel(20)->seconds();

    $job = runJob(new ExpireInvite($invite->id));

    expect(releasedFor($job))->toBeNull()
        ->and($invite->fresh()->status)->toBe($status);
})->with(['decline', 'cancel', 'accept']);

it('does nothing for an invite that no longer exists', function () {
    $job = runJob(new ExpireInvite(9999));

    expect(releasedFor($job))->toBeNull();
});

it('tries a timer job many times so that releases do not fail it', function () {
    expect((new ExpireInvite(1))->tries)->toBe(5)
        ->and((new App\Jobs\Versus\CheckHeartbeat(1, 1))->tries)->toBe(0)
        ->and((new App\Jobs\Versus\CheckHeartbeat(1, 1))->maxExceptions)->toBe(3)
        ->and((new App\Jobs\Versus\DeclareAtDeadline(1))->tries)->toBe(5)
        ->and((new App\Jobs\Versus\ForfeitIfAway(1, 1))->tries)->toBe(5)
        ->and((new App\Jobs\Versus\CheckPresence(1, 1))->tries)->toBe(5)
        ->and((new App\Jobs\Versus\SweepActiveDuels)->tries)->toBe(5);
});

it('reads the current invite of the caller and settles an overdue one', function () {
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);

    $this->actingAs($this->b)->getJson('/api/versus/current')->assertOk()
        ->assertJsonPath('invite.id', $invite->id)->assertJsonPath('invite.role', 'opponent');

    $this->travel(16)->seconds();
    $this->actingAs($this->b)->getJson('/api/versus/current')->assertOk()->assertJsonPath('invite', null);
    $this->actingAs($this->a)->getJson('/api/versus/current')->assertOk()->assertJsonPath('invite', null);
    expect($invite->fresh()->status)->toBe(DuelInviteStatus::Expired);
});
