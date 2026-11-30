<?php

use App\Enums\DuelEndReason;
use App\Enums\DuelStatus;
use App\Enums\Game;
use App\Events\Realtime\VersusDuelChanged;
use App\Jobs\Versus\CheckPresence;
use App\Jobs\Versus\DeclareAtDeadline;
use App\Models\User;
use App\Versus\DuelReferee;
use App\Versus\VersusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->duel = startDuel($this->a, $this->b);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('broadcasts a scoring action to both players with the new totals', function () {
    Event::fake([VersusDuelChanged::class]);

    duelScore($this->duel, $this->a, 1);

    Event::assertDispatchedTimes(VersusDuelChanged::class, 2);
    $views = [];
    Event::assertDispatched(VersusDuelChanged::class, function (VersusDuelChanged $event) use (&$views) {
        $views[$event->userId] = $event->broadcastWith();

        return true;
    });
    expect($views[$this->a->id]['me']['total'])->toBe(10)
        ->and($views[$this->a->id]['opponent']['total'])->toBe(0)
        ->and($views[$this->b->id]['opponent']['total'])->toBe(10)
        ->and($views[$this->b->id]['me']['total'])->toBe(0)
        ->and($views[$this->b->id]['opponent']['rounds']['quickfire'])->toBe(['score' => 10, 'max' => 100, 'completed' => false])
        ->and($views[$this->a->id]['game_id'])->toBe(duelPlayOf($this->duel, $this->a)->id);
});

it('sends nothing for an action that changes no score and finishes no round', function () {
    $this->actingAs($this->a);
    play(duelPlayOf($this->duel, $this->a)->id, 'longest-word/stop')->assertOk();
    Event::fake([VersusDuelChanged::class]);

    $this->getJson('/api/games/'.duelPlayOf($this->duel, $this->a)->id)->assertOk();
    play(duelPlayOf($this->duel, $this->a)->id, 'steps/next')->assertOk();

    Event::assertNothingDispatched();
});

it('sets the finish deadline at the first Full Time and queues the job for it', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00.400'));

    duelFinish($this->duel, $this->a);

    $duel = $this->duel->fresh();
    expect($duel->finish_deadline_at->toDateTimeString())->toBe('2026-12-02 10:02:00')
        ->and($duel->status)->toBe(DuelStatus::Active)
        ->and($duel->end_reason)->toBeNull();
    Queue::assertPushed(DeclareAtDeadline::class, fn (DeclareAtDeadline $job) => $job->duelId === $duel->id
        && Carbon::parse($job->delay)->toDateTimeString() === '2026-12-02 10:02:00');
});

it('announces the finish deadline to both players', function () {
    Event::fake([VersusDuelChanged::class]);

    duelFinish($this->duel, $this->a);

    $deadlines = [];
    Event::assertDispatched(VersusDuelChanged::class, function (VersusDuelChanged $event) use (&$deadlines) {
        $deadlines[$event->userId] = $event->broadcastWith();

        return true;
    });
    expect($deadlines[$this->b->id]['finish_deadline_at_ms'])->toBe($this->duel->fresh()->finish_deadline_at->getTimestampMs())
        ->and($deadlines[$this->a->id]['me']['finished'])->toBeTrue()
        ->and($deadlines[$this->b->id]['opponent']['finished'])->toBeTrue()
        ->and($deadlines[$this->b->id]['me']['finished'])->toBeFalse();
});

it('keeps the deadline of the first Full Time when the second player finishes later', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    duelFinish($this->duel, $this->a);

    $this->travel(30)->seconds();
    duelFinish($this->duel, $this->b);

    $duel = $this->duel->fresh();
    expect($duel->finish_deadline_at->toDateTimeString())->toBe('2026-12-02 10:02:00');
});

it('declares the result when the second player finishes: the higher total wins', function () {
    duelScore($this->duel, $this->a, 3);
    duelScore($this->duel, $this->b, 1);
    duelFinish($this->duel, $this->a);
    duelFinish($this->duel, $this->b);

    $duel = $this->duel->fresh();
    expect($duel->status)->toBe(DuelStatus::Finished)
        ->and($duel->end_reason)->toBe(DuelEndReason::Completed)
        ->and($duel->winner_id)->toBe($this->a->id)
        ->and($duel->forfeited_by)->toBeNull()
        ->and($duel->finished_at)->not->toBeNull();
    $state = app(VersusService::class)->activeDuelOf($this->a);
    expect($state)->toBeNull();
});

it('declares equal totals a draw', function () {
    duelScore($this->duel, $this->a, 2);
    duelScore($this->duel, $this->b, 2);
    duelFinish($this->duel, $this->a);
    duelFinish($this->duel, $this->b);

    $duel = $this->duel->fresh();
    expect($duel->status)->toBe(DuelStatus::Finished)
        ->and($duel->winner_id)->toBeNull()
        ->and($duel->end_reason)->toBe(DuelEndReason::Completed);
    $this->actingAs($this->a)->getJson("/api/versus/duels/{$duel->id}")->assertOk()
        ->assertJsonPath('result.outcome', 'draw')->assertJsonPath('result.winner_id', null);
    $this->actingAs($this->b)->getJson("/api/versus/duels/{$duel->id}")->assertOk()->assertJsonPath('result.outcome', 'draw');
});

it('declares at the finish deadline and keeps the score so far of the unfinished player', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    duelScore($this->duel, $this->a, 1);
    duelScore($this->duel, $this->b, 4);
    duelFinish($this->duel, $this->a);

    // Before the deadline the job releases itself and changes nothing.
    $this->travel(100)->seconds();
    $job = runJob(new DeclareAtDeadline($this->duel->id));
    expect(releasedFor($job))->toBe(20)
        ->and($this->duel->fresh()->status)->toBe(DuelStatus::Active);

    $this->travel(20)->seconds();
    $job = runJob(new DeclareAtDeadline($this->duel->id));

    $duel = $this->duel->fresh();
    expect(releasedFor($job))->toBeNull()
        ->and($duel->status)->toBe(DuelStatus::Finished)
        ->and($duel->end_reason)->toBe(DuelEndReason::Deadline)
        ->and($duel->winner_id)->toBe($this->b->id)
        ->and(duelPlayOf($this->duel, $this->b)->isFinished())->toBeTrue()
        ->and(duelPlayOf($this->duel, $this->b)->total_score)->toBe(40)
        ->and(duelPlayOf($this->duel, $this->a)->total_score)->toBe(10);
});

it('does nothing at the deadline when the battle is already declared', function () {
    duelFinish($this->duel, $this->a);
    duelFinish($this->duel, $this->b);
    $before = $this->duel->fresh();

    $job = runJob(new DeclareAtDeadline($this->duel->id));

    expect(releasedFor($job))->toBeNull()
        ->and($this->duel->fresh()->end_reason)->toBe(DuelEndReason::Completed)
        ->and($this->duel->fresh()->updated_at->equalTo($before->updated_at))->toBeTrue();
});

it('makes a forfeit a loss whatever the totals, and declares exactly once', function () {
    duelScore($this->duel, $this->a, 10);
    duelScore($this->duel, $this->b, 1);

    $this->actingAs($this->a)->postJson('/api/versus/current/forfeit')->assertOk()
        ->assertJsonPath('status', 'finished')
        ->assertJsonPath('result.outcome', 'forfeit')
        ->assertJsonPath('result.reason', 'forfeit')
        ->assertJsonPath('result.forfeited_by', $this->a->id)
        ->assertJsonPath('result.winner_id', $this->b->id);

    $duel = $this->duel->fresh();
    expect($duel->winner_id)->toBe($this->b->id)
        ->and($duel->forfeited_by)->toBe($this->a->id)
        ->and($duel->end_reason)->toBe(DuelEndReason::Forfeit)
        ->and(duelPlayOf($this->duel, $this->a)->total_score)->toBe(100)
        ->and(duelPlayOf($this->duel, $this->b)->isFinished())->toBeTrue();

    // A second forfeit, a late declaration and a late job change nothing.
    $this->postJson('/api/versus/current/forfeit')->assertNotFound()->assertExactJson(['message' => 'No battle in progress.']);
    app(DuelReferee::class)->declare($this->duel, DuelEndReason::Forfeit, $this->b);
    app(DuelReferee::class)->declare($this->duel, DuelEndReason::Deadline);
    runJob(new DeclareAtDeadline($this->duel->id));
    $again = $this->duel->fresh();
    expect($again->winner_id)->toBe($this->b->id)
        ->and($again->forfeited_by)->toBe($this->a->id)
        ->and($again->end_reason)->toBe(DuelEndReason::Forfeit);
});

it('refuses a game action and a finish on a declared battle with This battle is over', function () {
    $playA = duelPlayOf($this->duel, $this->a);
    $this->actingAs($this->b)->postJson('/api/versus/current/forfeit')->assertOk();

    $this->actingAs($this->a);
    play($playA->id, 'quickfire/answer', ['index' => 0, 'option' => 0])->assertConflict()->assertExactJson(['message' => 'This battle is over.']);
    play($playA->id, 'finish')->assertConflict()->assertExactJson(['message' => 'This battle is over.']);
    play($playA->id, 'longest-word/stop')->assertConflict()->assertExactJson(['message' => 'This battle is over.']);
    // Reading stays allowed.
    $this->getJson("/api/games/{$playA->id}")->assertOk();
});

it('answers a retried finish of the player whose finish declared the battle with the finished game', function () {
    duelScore($this->duel, $this->a, 1);
    duelFinish($this->duel, $this->a);
    $playB = duelPlayOf($this->duel, $this->b);
    $this->actingAs($this->b);
    play($playB->id, 'finish')->assertOk();
    expect($this->duel->fresh()->end_reason)->toBe(DuelEndReason::Completed);

    // A double tap, a lost response or a second tab: the play is finished already, so it is answered as it is.
    play($playB->id, 'finish')->assertOk()->assertJsonPath('id', $playB->id)->assertJsonPath('status', 'finished');

    expect($this->duel->fresh()->end_reason)->toBe(DuelEndReason::Completed);
});

it('takes no lock when a finished play of a finished battle is read', function () {
    duelFinish($this->duel, $this->a);
    duelFinish($this->duel, $this->b);
    $playA = duelPlayOf($this->duel, $this->a);
    $before = $this->duel->fresh();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $this->actingAs($this->a)->getJson("/api/games/{$playA->id}")->assertOk()->assertJsonPath('versus.status', 'finished');

    expect(array_values(array_filter($queries, fn (string $sql) => str_contains(mb_strtolower($sql), 'for update'))))->toBe([])
        ->and($this->duel->fresh()->updated_at->equalTo($before->updated_at))->toBeTrue()
        ->and($this->duel->fresh()->end_reason)->toBe(DuelEndReason::Completed);
});

it('refuses an action and a finish after the finish deadline with no job run, and declares with the totals from before', function (string $kind) {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    duelScore($this->duel, $this->a, 1);
    duelScore($this->duel, $this->b, 2);
    duelFinish($this->duel, $this->a);
    $playB = duelPlayOf($this->duel, $this->b);
    $puzzle = puzzlesOf($playB->id, Game::Quickfire)[2];

    $this->travel(121)->seconds();
    $this->actingAs($this->b);
    $response = $kind === 'answer'
        ? play($playB->id, 'quickfire/answer', ['index' => 2, 'option' => $puzzle->solution['answer_index']])
        : play($playB->id, 'finish');

    $response->assertConflict()->assertExactJson(['message' => 'This battle is over.']);
    $duel = $this->duel->fresh();
    expect($duel->status)->toBe(DuelStatus::Finished)
        ->and($duel->end_reason)->toBe(DuelEndReason::Deadline)
        ->and($duel->winner_id)->toBe($this->b->id)
        ->and(duelPlayOf($this->duel, $this->b)->total_score)->toBe(20)
        ->and(duelPlayOf($this->duel, $this->a)->total_score)->toBe(10);
})->with(['answer', 'finish']);

it('refuses an action and a finish once a reconnect window has passed with no job run, and forfeits the one away', function (string $kind, string $actor) {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    duelScore($this->duel, $this->a, 1);
    $this->presence->online($this->a->id);
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    $user = $actor === 'away' ? $this->b : $this->a;
    $play = duelPlayOf($this->duel, $user);
    $next = $actor === 'away' ? 0 : 1;
    $puzzle = puzzlesOf($play->id, Game::Quickfire)[$next];

    $this->travel(31)->seconds();
    $this->actingAs($user);
    $response = $kind === 'answer'
        ? play($play->id, 'quickfire/answer', ['index' => $next, 'option' => $puzzle->solution['answer_index']])
        : play($play->id, 'finish');

    $response->assertConflict()->assertExactJson(['message' => 'This battle is over.']);
    $duel = $this->duel->fresh();
    expect($duel->status)->toBe(DuelStatus::Finished)
        ->and($duel->end_reason)->toBe(DuelEndReason::Disconnect)
        ->and($duel->forfeited_by)->toBe($this->b->id)
        ->and($duel->winner_id)->toBe($this->a->id)
        ->and(duelPlayOf($this->duel, $this->b)->total_score)->toBe(0)
        ->and(duelPlayOf($this->duel, $this->a)->total_score)->toBe(10);
})->with(['answer', 'finish'])->with(['away', 'other']);

it('lets an action through when the reconnect window has passed but the player is back', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    $this->presence->online($this->a->id, $this->b->id);
    $this->travel(31)->seconds();
    app(VersusService::class)->heartbeat($this->b);
    app(VersusService::class)->heartbeat($this->a);
    $play = duelPlayOf($this->duel, $this->b);
    $puzzle = puzzlesOf($play->id, Game::Quickfire)[0];

    $this->actingAs($this->b);
    play($play->id, 'quickfire/answer', ['index' => 0, 'option' => $puzzle->solution['answer_index']])->assertOk();

    expect($this->duel->fresh()->status)->toBe(DuelStatus::Active)
        ->and($this->duel->fresh()->opponent_away_until)->toBeNull();
});

it('applies a passed finish deadline when a battle is read, with the queue down', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    duelFinish($this->duel, $this->a);

    $this->travel(121)->seconds();
    $this->actingAs($this->b)->getJson('/api/versus/current')->assertOk()->assertJsonPath('duel', null);

    $duel = $this->duel->fresh();
    expect($duel->status)->toBe(DuelStatus::Finished)
        ->and($duel->end_reason)->toBe(DuelEndReason::Deadline);
});

it('applies a passed finish deadline when the play is read', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    duelFinish($this->duel, $this->a);

    $this->travel(121)->seconds();
    $this->actingAs($this->a)->getJson('/api/games/'.duelPlayOf($this->duel, $this->a)->id)->assertOk()->assertJsonPath('versus.status', 'finished');

    expect($this->duel->fresh()->end_reason)->toBe(DuelEndReason::Deadline);
});

it('keeps each Longest Word clock on its own and running while a player is away', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $playA = duelPlayOf($this->duel, $this->a);
    $playB = duelPlayOf($this->duel, $this->b);
    $this->actingAs($this->a);
    play($playA->id, 'longest-word/stop')->assertOk();

    $roundA = playRoundOf($playA->id, Game::LongestWord);
    $roundB = playRoundOf($playB->id, Game::LongestWord);
    expect($roundA->state['phase'])->toBe('play')
        ->and($roundA->state['play_ends_at'])->not->toBeNull()
        ->and($roundB->state['phase'])->toBe('pick')
        ->and($roundB->state['play_ends_at'])->toBeNull();

    // A is away: nothing pauses or resets the clock, the round ends on the next read.
    app(DuelReferee::class)->markAway($this->duel, $this->a->id, now()->toImmutable());
    $this->travel(70)->seconds();
    $this->getJson("/api/games/{$playA->id}")->assertOk();

    expect(playRoundOf($playA->id, Game::LongestWord)->state['phase'])->toBe('done')
        ->and(playRoundOf($playA->id, Game::LongestWord)->state['play_ends_at'])->toBe($roundA->state['play_ends_at'])
        ->and(playRoundOf($playB->id, Game::LongestWord)->state['phase'])->toBe('pick')
        ->and($this->duel->fresh()->awayUntil($this->a->id))->not->toBeNull();
});
