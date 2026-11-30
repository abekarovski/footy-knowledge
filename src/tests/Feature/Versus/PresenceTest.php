<?php

use App\Enums\DuelEndReason;
use App\Events\Realtime\VersusDuelChanged;
use App\Jobs\Versus\CheckPresence;
use App\Jobs\Versus\ForfeitIfAway;
use App\Jobs\Versus\SweepActiveDuels;
use App\Models\Duel;
use App\Models\User;
use App\Versus\PresenceListener;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Reverb\Events\ChannelCreated;
use Laravel\Reverb\Events\ChannelRemoved;
use Laravel\Reverb\Protocols\Pusher\Channels\Channel;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $this->duel = startDuel($this->a, $this->b);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('marks a player away 30 seconds from the drop when the socket is gone', function () {
    Queue::fake();
    $this->presence->online($this->a->id);
    $this->presence->offline($this->b->id);
    $this->travel(4)->seconds();
    $droppedAt = now()->subSeconds(4)->getTimestampMs();
    Event::fake([VersusDuelChanged::class]);

    runJob(new CheckPresence($this->b->id, $droppedAt));

    $duel = $this->duel->fresh();
    expect($duel->opponent_away_until->toDateTimeString())->toBe('2026-12-02 10:00:30')
        ->and($duel->challenger_away_until)->toBeNull();
    Queue::assertPushed(ForfeitIfAway::class, fn (ForfeitIfAway $job) => $job->duelId === $duel->id
        && $job->userId === $this->b->id && Carbon::parse($job->delay)->toDateTimeString() === '2026-12-02 10:00:30');
    $states = [];
    Event::assertDispatched(VersusDuelChanged::class, function (VersusDuelChanged $e) use (&$states) {
        $states[$e->userId] = $e->broadcastWith();

        return true;
    });
    expect($states[$this->a->id]['opponent']['away_until_ms'])->toBe(Carbon::parse('2026-12-02 10:00:30')->getTimestampMs())
        ->and($states[$this->b->id]['me']['away_until_ms'])->toBe(Carbon::parse('2026-12-02 10:00:30')->getTimestampMs())
        ->and($states[$this->a->id]['me']['away_until_ms'])->toBeNull();
});

it('does not move an away deadline that is already set', function () {
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    $this->travel(5)->seconds();

    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));

    expect($this->duel->fresh()->opponent_away_until->toDateTimeString())->toBe('2026-12-02 10:00:30');
});

it('clears an away mark when the player is online with a fresh heartbeat', function () {
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    expect($this->duel->fresh()->opponent_away_until)->not->toBeNull();
    $this->presence->online($this->b->id);
    Event::fake([VersusDuelChanged::class]);

    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));

    expect($this->duel->fresh()->opponent_away_until)->toBeNull();
    Event::assertDispatchedTimes(VersusDuelChanged::class, 2);
});

it('sets nothing when presence is unknown and the heartbeat is fresh', function () {
    $this->presence->unknown($this->b->id);
    Event::fake([VersusDuelChanged::class]);

    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));

    expect($this->duel->fresh()->opponent_away_until)->toBeNull();
    Event::assertNothingDispatched();
});

it('treats unknown presence with a stale heartbeat as away', function () {
    $this->presence->unknown($this->b->id);
    $this->travel(11)->seconds();

    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));

    expect($this->duel->fresh()->opponent_away_until)->not->toBeNull();
});

it('does nothing for a player who is in no battle', function () {
    $c = User::factory()->create();

    $job = runJob(new CheckPresence($c->id, now()->getTimestampMs()));

    expect(releasedFor($job))->toBeNull();
});

it('forfeits the away player at the reconnect deadline: a disconnect', function () {
    $this->presence->online($this->a->id);
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    $this->travel(20)->seconds();

    $early = runJob(new ForfeitIfAway($this->duel->id, $this->b->id));
    expect(releasedFor($early))->toBe(10)
        ->and($this->duel->fresh()->end_reason)->toBeNull();

    $this->travel(10)->seconds();
    $job = runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    expect(releasedFor($job))->toBeNull()
        ->and($duel->end_reason)->toBe(DuelEndReason::Disconnect)
        ->and($duel->forfeited_by)->toBe($this->b->id)
        ->and($duel->winner_id)->toBe($this->a->id);
});

it('clears the mark instead when the player is back at the deadline', function () {
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    $this->presence->online($this->a->id, $this->b->id);
    $this->travel(30)->seconds();
    Duel::query()->whereKey($this->duel->id)->update(['opponent_seen_at' => now()]);

    $job = runJob(new ForfeitIfAway($this->duel->id, $this->b->id));

    $duel = $this->duel->fresh();
    expect(releasedFor($job))->toBeNull()
        ->and($duel->end_reason)->toBeNull()
        ->and($duel->opponent_away_until)->toBeNull()
        ->and($duel->status->value)->toBe('active');
});

it('does nothing in the away job when the mark was cleared or the battle is over', function () {
    $job = runJob(new ForfeitIfAway($this->duel->id, $this->b->id));
    expect(releasedFor($job))->toBeNull();

    app(App\Versus\DuelReferee::class)->declare($this->duel, DuelEndReason::Deadline);
    $job = runJob(new ForfeitIfAway($this->duel->id, $this->b->id));
    expect(releasedFor($job))->toBeNull();
});

it('dispatches a presence check for a channel of a player in a battle only', function () {
    Queue::fake();
    $listener = new PresenceListener;
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));

    $listener->channelRemoved('private-users.'.$this->a->id);
    $listener->channelRemoved('private-users.'.$this->a->id.'x');
    $listener->channelRemoved('presence-users.'.$this->a->id);
    $listener->channelRemoved('private-users.');
    $listener->channelRemoved('private-other.'.$this->a->id);
    $other = User::factory()->create();
    $listener->channelRemoved('private-users.'.$other->id);

    Queue::assertPushed(CheckPresence::class, 1);
    Queue::assertPushed(CheckPresence::class, fn (CheckPresence $job) => $job->userId === $this->a->id
        && $job->droppedAtMs === now()->getTimestampMs()
        && Carbon::parse($job->delay)->toDateTimeString() === '2026-12-02 10:00:03');
});

it('queues a check for a created channel with no drop time', function () {
    Queue::fake();
    $listener = new PresenceListener;
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));

    $listener->channelCreated('private-users.'.$this->a->id);
    $listener->channelCreated('private-users.'.User::factory()->create()->id);

    Queue::assertPushed(CheckPresence::class, 1);
    Queue::assertPushed(CheckPresence::class, fn (CheckPresence $job) => $job->userId === $this->a->id
        && $job->droppedAtMs === null
        && Carbon::parse($job->delay)->toDateTimeString() === '2026-12-02 10:00:03');
});

it('listens to the channels of the realtime server and counts a drop only from a removed channel', function () {
    Queue::fake();
    foreach ([ChannelCreated::class, ChannelRemoved::class] as $event) {
        $channel = Mockery::mock(Channel::class);
        $channel->shouldReceive('name')->andReturn('private-users.'.$this->b->id);

        event(new $event($channel));
    }

    $times = [];
    Queue::assertPushed(CheckPresence::class, function (CheckPresence $job) use (&$times) {
        $times[] = $job->droppedAtMs;

        return true;
    });
    expect($times)->toHaveCount(2)
        ->and(count(array_filter($times, fn ($t) => $t === null)))->toBe(1);
});

it('never starts a reconnect window from a check that has no drop time', function () {
    $this->presence->offline($this->b->id);

    runJob(new CheckPresence($this->b->id, null));

    expect($this->duel->fresh()->opponent_away_until)->toBeNull();
});

it('still clears an away mark from a check that has no drop time', function () {
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    expect($this->duel->fresh()->opponent_away_until)->not->toBeNull();
    $this->presence->online($this->b->id);

    runJob(new CheckPresence($this->b->id, null));

    expect($this->duel->fresh()->opponent_away_until)->toBeNull();
});

it('sweeps every player of an active battle and no other', function () {
    $c = User::factory()->create();
    $d = User::factory()->create();
    $finished = startDuel($c, $d);
    app(App\Versus\DuelReferee::class)->declare($finished, DuelEndReason::Forfeit, $d);
    Queue::fake();

    runJob(new SweepActiveDuels);

    $users = [];
    Queue::assertPushed(CheckPresence::class, function (CheckPresence $job) use (&$users) {
        $users[] = $job->userId;

        return true;
    });
    expect(collect($users)->sort()->values()->all())->toBe([$this->a->id, $this->b->id]);
});

it('sweeps ten seconds after reverb starts and for no other command', function () {
    Queue::fake();

    event(new CommandStarting('queue:work', new ArrayInput([]), new NullOutput));
    Queue::assertNothingPushed();

    event(new CommandStarting('reverb:start', new ArrayInput([]), new NullOutput));
    Queue::assertPushed(SweepActiveDuels::class, fn ($job) => Carbon::parse($job->delay)->toDateTimeString() === '2026-12-02 10:00:10');
});
