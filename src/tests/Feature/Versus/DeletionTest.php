<?php

use App\Accounts\AccountDeleter;
use App\Enums\DuelEndReason;
use App\Enums\DuelInviteStatus;
use App\Events\Realtime\VersusDuelChanged;
use App\Events\Realtime\VersusInviteChanged;
use App\Models\Duel;
use App\Models\Notification;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\RoundSet;
use App\Models\User;
use App\Versus\VersusService;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    seedContent();
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF), as in AccountTest.
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    config(['session.driver' => 'database']);
    $this->a = User::factory()->create(['name' => 'Ann Alpha', 'password' => 'secret123']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->versus = app(VersusService::class);
});

it('ends a running battle as a forfeit of the deleted player and keeps every row of it', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 5);
    duelScore($duel, $this->b, 1);
    $rows = [Duel::query()->count(), RoundSet::query()->count(), Play::query()->count(), PlayRound::query()->count()];
    Event::fake([VersusDuelChanged::class]);

    $this->actingAs($this->a)->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    $fresh = $duel->fresh();
    expect($fresh->status->value)->toBe('finished')
        ->and($fresh->end_reason)->toBe(DuelEndReason::Forfeit)
        ->and($fresh->forfeited_by)->toBe($this->a->id)
        ->and($fresh->winner_id)->toBe($this->b->id)
        ->and([Duel::query()->count(), RoundSet::query()->count(), Play::query()->count(), PlayRound::query()->count()])->toBe($rows)
        ->and(duelPlayOf($duel, $this->a)->total_score)->toBe(50)
        ->and(duelPlayOf($duel, $this->b)->total_score)->toBe(10)
        ->and(duelPlayOf($duel, $this->a)->isFinished())->toBeTrue();

    // The event after the commit reads the anonymised rows.
    $states = [];
    Event::assertDispatched(VersusDuelChanged::class, function (VersusDuelChanged $e) use (&$states) {
        $states[$e->userId] = $e->broadcastWith();

        return true;
    });
    expect($states[$this->b->id]['opponent']['name'])->toBe('Deleted player')
        ->and($states[$this->b->id]['result'])->toBe([
            'outcome' => 'win', 'reason' => 'forfeit', 'winner_id' => $this->b->id, 'forfeited_by' => $this->a->id,
        ]);
});

it('shows the opponent the deleted player in the battle, the history and the stats', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->b, 2);
    app(AccountDeleter::class)->delete($this->a);

    $detail = $this->actingAs($this->b)->getJson("/api/versus/duels/{$duel->id}")->assertOk();
    expect($detail->json('opponent.name'))->toBe('Deleted player')
        ->and($detail->json('opponent.id'))->toBe($this->a->id)
        ->and($detail->json('result.forfeited_by'))->toBe($this->a->id)
        ->and($detail->json('me.total'))->toBe(20)
        ->and($detail->json('opponent.rounds.quickfire.score'))->toBe(0);

    $row = $this->getJson('/api/me/versus')->assertOk()->json('data.0');
    expect($row['opponent'])->toBe(['id' => $this->a->id, 'name' => 'Deleted player'])
        ->and($row['outcome'])->toBe('win')
        ->and($row['reason'])->toBe('forfeit');
    $this->getJson('/api/me/versus/stats')->assertOk()
        ->assertExactJson(['played' => 1, 'won' => 1, 'drawn' => 0, 'lost' => 0, 'points' => 20]);
});

it('withdraws a pending invite the deleted player sent and declines one the player received', function () {
    $c = User::factory()->create(['name' => 'Cat Gamma']);
    $this->presence->online($this->b->id, $this->a->id);
    $sent = $this->versus->challenge($this->a, (string) $this->b->id);

    Event::fake([VersusInviteChanged::class]);
    app(AccountDeleter::class)->delete($this->a);

    expect($sent->fresh()->status)->toBe(DuelInviteStatus::Withdrawn)
        ->and(Notification::query()->where('notifiable_id', $this->b->id)->sole()->data['outcome'])->toBe('withdrawn');
    $told = [];
    Event::assertDispatched(VersusInviteChanged::class, function (VersusInviteChanged $e) use (&$told) {
        $told[$e->userId] = $e->broadcastWith();

        return true;
    });
    expect($told[$this->b->id]['status'])->toBe('withdrawn')
        ->and($told[$this->b->id]['challenger']['name'])->toBe('Deleted player');

    $received = $this->versus->challenge($c, (string) $this->b->id);
    app(AccountDeleter::class)->delete($this->b);
    expect($received->fresh()->status)->toBe(DuelInviteStatus::Declined)
        ->and(Notification::query()->where('notifiable_id', $this->b->id)->count())->toBe(0);
});

it('deletes the account of a player with no battle without touching any', function () {
    $c = User::factory()->create();
    $duel = startDuel($this->b, $c);

    app(AccountDeleter::class)->delete($this->a);

    expect($duel->fresh()->status->value)->toBe('active');
});

it('refuses an unknown player for a challenge to the deleted account, also for a Rematch', function () {
    $duel = startDuel($this->a, $this->b);
    app(AccountDeleter::class)->delete($this->a);

    $this->actingAs($this->b)->postJson('/api/versus/invites', ['player' => (string) $this->a->id])->assertNotFound();
    $this->actingAs($this->b)->postJson("/api/versus/duels/{$duel->id}/rematch")
        ->assertNotFound()->assertExactJson(['message' => 'No player found.']);
});

it('keeps the battle for both players when the deleted player was the winner', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 3);
    duelFinish($duel, $this->a);
    duelFinish($duel, $this->b);
    expect($duel->fresh()->winner_id)->toBe($this->a->id);

    app(AccountDeleter::class)->delete($this->a);

    $row = $this->actingAs($this->b)->getJson('/api/me/versus')->assertOk()->json('data.0');
    expect($row['outcome'])->toBe('loss')
        ->and($row['opponent']['name'])->toBe('Deleted player')
        ->and($row['opponent_total'])->toBe(30);
});
