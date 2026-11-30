<?php

use App\Enums\DuelEndReason;
use App\Events\Realtime\VersusDuelChanged;
use App\Game\GameService;
use App\Jobs\Versus\CheckHeartbeat;
use App\Jobs\Versus\ForfeitIfAway;
use App\Models\Duel;
use App\Models\User;
use App\Notifications\Notifier;
use App\Versus\DuelReferee;
use App\Versus\Presence;
use App\Versus\VersusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $this->duel = startDuel($this->a, $this->b);
    // The sockets are open the whole time: only the heartbeat decides.
    $this->presence->online($this->a->id, $this->b->id);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('writes the time of the heartbeat and answers 204', function () {
    $this->travel(5)->seconds();

    $this->actingAs($this->b)->postJson('/api/versus/heartbeat')->assertNoContent();

    $duel = $this->duel->fresh();
    expect($duel->opponent_seen_at->toDateTimeString())->toBe('2026-12-02 10:00:05')
        ->and($duel->challenger_seen_at->toDateTimeString())->toBe('2026-12-02 10:00:00');
    $this->actingAs($this->a)->postJson('/api/versus/heartbeat')->assertNoContent();
    expect($this->duel->fresh()->challenger_seen_at->toDateTimeString())->toBe('2026-12-02 10:00:05');
});

it('answers 204 with no battle and writes nothing, and refuses a guest', function () {
    $c = User::factory()->create();

    $this->actingAs($c)->postJson('/api/versus/heartbeat')->assertNoContent();

    app(DuelReferee::class)->declare($this->duel, DuelEndReason::Deadline);
    $this->actingAs($this->a)->postJson('/api/versus/heartbeat')->assertNoContent();
    expect($this->duel->fresh()->challenger_seen_at->toDateTimeString())->toBe('2026-12-02 10:00:00');
});

it('refuses a heartbeat of a guest', function () {
    $this->postJson('/api/versus/heartbeat')->assertUnauthorized();
});

it('marks a player away ten seconds after the last beat, with the socket open', function () {
    Queue::fake();
    $this->travel(11)->seconds();
    Duel::query()->whereKey($this->duel->id)->update(['challenger_seen_at' => now()]);
    Event::fake([VersusDuelChanged::class]);

    $job = runJob(new CheckHeartbeat($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    // seen 10:00:00 + 10 s timeout + 30 s reconnect.
    expect($duel->opponent_away_until->toDateTimeString())->toBe('2026-12-02 10:00:40')
        ->and($duel->challenger_away_until)->toBeNull()
        ->and(releasedFor($job))->toBe(10);
    Queue::assertPushed(ForfeitIfAway::class, fn (ForfeitIfAway $j) => $j->userId === $this->b->id
        && Carbon::parse($j->delay)->toDateTimeString() === '2026-12-02 10:00:40');
    Event::assertDispatchedTimes(VersusDuelChanged::class, 2);
});

it('releases the watch with the time left until the next beat is due when the beat is fresh', function () {
    $this->travel(4)->seconds();
    app(VersusService::class)->heartbeat($this->b);

    $job = runJob(new CheckHeartbeat($this->duel->id, $this->b->id));

    // Last beat 10:00:04, due by 10:00:14, now 10:00:04.
    expect(releasedFor($job))->toBe(10)
        ->and($this->duel->fresh()->opponent_away_until)->toBeNull();

    $this->travel(6)->seconds();
    $job = runJob(new CheckHeartbeat($this->duel->id, $this->b->id));
    expect(releasedFor($job))->toBe(4)
        ->and($this->duel->fresh()->opponent_away_until)->toBeNull();
});

it('keeps watching while a player is already away, and never moves the deadline', function () {
    $this->travel(11)->seconds();
    runJob(new CheckHeartbeat($this->duel->id, $this->b->id));
    $first = $this->duel->fresh()->opponent_away_until;
    $this->travel(3)->seconds();

    $job = runJob(new CheckHeartbeat($this->duel->id, $this->b->id));

    expect(releasedFor($job))->toBe(10)
        ->and($this->duel->fresh()->opponent_away_until->equalTo($first))->toBeTrue();
});

it('ends the watch without a release once the battle is over', function () {
    app(DuelReferee::class)->declare($this->duel, DuelEndReason::Deadline);

    $job = runJob(new CheckHeartbeat($this->duel->id, $this->b->id));

    expect(releasedFor($job))->toBeNull();
});

it('clears the away mark when a beat arrives and the socket is open', function () {
    $this->travel(11)->seconds();
    runJob(new CheckHeartbeat($this->duel->id, $this->b->id));
    expect($this->duel->fresh()->opponent_away_until)->not->toBeNull();
    $this->travel(2)->seconds();
    Event::fake([VersusDuelChanged::class]);

    $this->actingAs($this->b)->postJson('/api/versus/heartbeat')->assertNoContent();

    expect($this->duel->fresh()->opponent_away_until)->toBeNull();
    Event::assertDispatchedTimes(VersusDuelChanged::class, 2);
});

it('clears an away mark set after the beat read the battle', function () {
    $service = app(VersusService::class);
    $stale = $service->activeDuelOf($this->b);
    expect($stale->opponent_away_until)->toBeNull();
    // The check job marks the player away between the beat's read and its write.
    $this->travel(11)->seconds();
    runJob(new CheckHeartbeat($this->duel->id, $this->b->id));
    expect($this->duel->fresh()->opponent_away_until)->not->toBeNull();
    $this->travel(2)->seconds();

    $service = Mockery::mock(VersusService::class, [
        app(GameService::class), app(DuelReferee::class), app(Notifier::class), app(Presence::class),
    ])->makePartial();
    $service->shouldReceive('activeDuelOf')->once()->andReturn($stale);
    $service->heartbeat($this->b);

    expect($this->duel->fresh()->opponent_away_until)->toBeNull();
});

it('keeps the away mark when a beat arrives and the socket is closed', function () {
    $this->travel(11)->seconds();
    runJob(new CheckHeartbeat($this->duel->id, $this->b->id));
    $this->presence->offline($this->b->id);
    $this->travel(2)->seconds();

    $this->actingAs($this->b)->postJson('/api/versus/heartbeat')->assertNoContent();

    expect($this->duel->fresh()->opponent_away_until)->not->toBeNull();
});

it('counts a player as away at the deadline when the heartbeat stayed stale although the socket is open', function () {
    $this->travel(11)->seconds();
    runJob(new CheckHeartbeat($this->duel->id, $this->b->id));
    // The other player keeps beating.
    $this->travel(30)->seconds();
    Duel::query()->whereKey($this->duel->id)->update(['challenger_seen_at' => now()]);

    runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    expect($duel->end_reason)->toBe(DuelEndReason::Disconnect)
        ->and($duel->forfeited_by)->toBe($this->b->id);
});
