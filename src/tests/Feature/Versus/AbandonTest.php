<?php

use App\Enums\DuelEndReason;
use App\Events\Realtime\VersusDuelChanged;
use App\Jobs\Versus\CheckPresence;
use App\Jobs\Versus\ForfeitIfAway;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $this->duel = startDuel($this->a, $this->b);
    // Both drop, A a moment before B.
    $this->presence->offline($this->a->id, $this->b->id);
    runJob(new CheckPresence($this->a->id, now()->getTimestampMs()));
    $this->travel(2)->seconds();
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('decides nothing at the first deadline while the other window is still running, then abandons at its end', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:30'));
    Event::fake([VersusDuelChanged::class]);

    $first = runJob(new ForfeitIfAway($this->duel->id, $this->a->id));

    expect(releasedFor($first))->toBeNull()
        ->and($this->duel->fresh()->status->value)->toBe('active')
        ->and($this->duel->fresh()->end_reason)->toBeNull();

    $this->travelTo(Carbon::parse('2026-12-02 10:00:32'));
    runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    expect($duel->end_reason)->toBe(DuelEndReason::Abandoned)
        ->and($duel->status->value)->toBe('finished')
        ->and($duel->winner_id)->toBeNull()
        ->and($duel->forfeited_by)->toBeNull();
    $results = [];
    Event::assertDispatched(VersusDuelChanged::class, function (VersusDuelChanged $e) use (&$results) {
        $results[$e->userId] = $e->broadcastWith()['result'];

        return true;
    });
    expect($results[$this->a->id])->toBe(['outcome' => 'abandoned', 'reason' => 'abandoned', 'winner_id' => null, 'forfeited_by' => null])
        ->and($results[$this->b->id])->toBe(['outcome' => 'abandoned', 'reason' => 'abandoned', 'winner_id' => null, 'forfeited_by' => null]);

    // A later job finds the battle declared.
    $this->travel(2)->seconds();
    $job = runJob(new ForfeitIfAway($this->duel->id, $this->a->id));
    expect(releasedFor($job))->toBeNull()
        ->and($this->duel->fresh()->end_reason)->toBe(DuelEndReason::Abandoned);
});

it('forfeits the first player when the later one is back before the later window ends', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:30'));
    runJob(new ForfeitIfAway($this->duel->id, $this->a->id));
    expect($this->duel->fresh()->status->value)->toBe('active');

    // B returns at 10:00:31, inside its own window (to 10:00:32).
    $this->travelTo(Carbon::parse('2026-12-02 10:00:31'));
    $this->presence->online($this->b->id);
    Queue::fake();
    app(App\Versus\VersusService::class)->heartbeat($this->b);

    // B's return queues a check of A's passed window at once.
    expect($this->duel->fresh()->opponent_away_until)->toBeNull();
    Queue::assertPushed(ForfeitIfAway::class, fn (ForfeitIfAway $job) => $job->duelId === $this->duel->id && $job->userId === $this->a->id);
    runJob(new ForfeitIfAway($this->duel->id, $this->a->id));

    $duel = $this->duel->fresh();
    expect($duel->end_reason)->toBe(DuelEndReason::Disconnect)
        ->and($duel->forfeited_by)->toBe($this->a->id)
        ->and($duel->winner_id)->toBe($this->b->id);
});

it('forfeits the first player at the end of the later window when the later player came back, even with no other job', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:30'));
    runJob(new ForfeitIfAway($this->duel->id, $this->a->id));
    $this->travelTo(Carbon::parse('2026-12-02 10:00:31'));
    $this->presence->online($this->b->id);
    Queue::fake();
    app(App\Versus\VersusService::class)->heartbeat($this->b);
    expect($this->duel->fresh()->opponent_away_until)->toBeNull();

    // The job at B's old window end finds B's mark cleared and still settles A's passed window.
    $this->travelTo(Carbon::parse('2026-12-02 10:00:32'));
    runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    expect($duel->end_reason)->toBe(DuelEndReason::Disconnect)
        ->and($duel->forfeited_by)->toBe($this->a->id);
});

it('forfeits the later player at the end of its window when the first player came back after the first deadline', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:30'));
    runJob(new ForfeitIfAway($this->duel->id, $this->a->id));
    expect($this->duel->fresh()->status->value)->toBe('active');

    // A returns at 10:00:31; B stays away past its window.
    $this->travelTo(Carbon::parse('2026-12-02 10:00:31'));
    $this->presence->online($this->a->id);
    app(App\Versus\VersusService::class)->heartbeat($this->a);
    runJob(new CheckPresence($this->a->id, now()->getTimestampMs()));
    expect($this->duel->fresh()->challenger_away_until)->toBeNull()
        ->and($this->duel->fresh()->status->value)->toBe('active');

    $this->travelTo(Carbon::parse('2026-12-02 10:00:32'));
    runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    expect($duel->end_reason)->toBe(DuelEndReason::Disconnect)
        ->and($duel->forfeited_by)->toBe($this->b->id)
        ->and($duel->winner_id)->toBe($this->a->id);
});

it('forfeits only the one who stays away when the other is back before the first deadline', function () {
    $this->presence->online($this->a->id);
    $this->travelTo(Carbon::parse('2026-12-02 10:00:20'));
    app(App\Versus\VersusService::class)->heartbeat($this->a);
    runJob(new CheckPresence($this->a->id, now()->getTimestampMs()));
    expect($this->duel->fresh()->challenger_away_until)->toBeNull();

    $this->travelTo(Carbon::parse('2026-12-02 10:00:32'));
    runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    expect($duel->end_reason)->toBe(DuelEndReason::Disconnect)
        ->and($duel->forfeited_by)->toBe($this->b->id)
        ->and($duel->winner_id)->toBe($this->a->id);
});

it('leaves abandoned battles out of the stats and lists them in the history as abandoned', function () {
    duelScore($this->duel, $this->a, 3);
    $this->travelTo(Carbon::parse('2026-12-02 10:00:32'));
    runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    foreach ([$this->a, $this->b] as $user) {
        $this->actingAs($user)->getJson('/api/me/versus/stats')->assertOk()
            ->assertExactJson(['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'points' => 0]);
    }
    $row = $this->actingAs($this->a)->getJson('/api/me/versus')->assertOk()->json('data.0');
    expect($row['id'])->toBe($this->duel->id)
        ->and($row['outcome'])->toBe('abandoned')
        ->and($row['reason'])->toBe('abandoned')
        ->and($row['opponent'])->toBe(['id' => $this->b->id, 'name' => 'Ben Beta'])
        ->and($row['my_total'])->toBe(30)
        ->and($row['opponent_total'])->toBe(0);
});
