<?php

use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Events\Realtime\VersusDuelChanged;
use App\Events\Realtime\VersusInviteChanged;
use App\Jobs\Versus\CheckHeartbeat;
use App\Models\Duel;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates one duel on one round set of kind duel with one play per player', function () {
    $this->freezeTime();

    $duel = startDuel($this->a, $this->b);

    $set = RoundSet::query()->sole();
    expect($set->kind)->toBe(RoundSetKind::Duel)
        ->and($duel->round_set_id)->toBe($set->id)
        ->and($duel->status->value)->toBe('active')
        ->and($duel->challenger_id)->toBe($this->a->id)
        ->and($duel->opponent_id)->toBe($this->b->id)
        ->and($duel->started_at->getTimestamp())->toBe(now()->getTimestamp())
        ->and($duel->challenger_seen_at->getTimestamp())->toBe(now()->getTimestamp())
        ->and($duel->opponent_seen_at->getTimestamp())->toBe(now()->getTimestamp())
        ->and($duel->finish_deadline_at)->toBeNull()
        ->and($duel->winner_id)->toBeNull()
        ->and(Duel::query()->count())->toBe(1)
        ->and(Play::query()->where('round_set_id', $set->id)->pluck('user_id')->sort()->values()->all())->toBe([$this->a->id, $this->b->id])
        ->and($set->rounds()->count())->toBe(5);
});

it('gives both players the same rounds, puzzles, letters and orders and the same state at the start', function () {
    $duel = startDuel($this->a, $this->b);
    $playA = duelPlayOf($duel, $this->a);
    $playB = duelPlayOf($duel, $this->b);

    foreach (Game::cases() as $game) {
        $roundA = playRoundOf($playA->id, $game);
        $roundB = playRoundOf($playB->id, $game);
        expect($roundA->round_id)->toBe($roundB->round_id)
            ->and(array_map(fn ($p) => $p->id, puzzlesOf($playA->id, $game)))->toBe(array_map(fn ($p) => $p->id, puzzlesOf($playB->id, $game)))
            ->and($roundA->state)->toBe($roundB->state)
            ->and($roundA->state)->not->toBeNull()
            ->and($roundA->id)->not->toBe($roundB->id);
    }
    expect(PlayRound::query()->where('play_id', $playA->id)->count())->toBe(5)
        ->and(playRoundOf($playA->id, Game::Quickfire)->round->roundPuzzles)->toHaveCount(10)
        ->and(playRoundOf($playA->id, Game::LongestWord)->round->payload['letters'])->toHaveCount(12)
        ->and(playRoundOf($playA->id, Game::Connections)->round->payload)->toHaveKey('right_order');
});

it('asks both players the same 10 Quickfire questions in the same order, 4 easy, 4 medium, 2 hard', function () {
    // The pool of this test only: 6 easy, 6 medium and 4 hard.
    Puzzle::query()->where('game', Game::Quickfire)->get()->each->update(['status' => PuzzleStatus::Retired]);
    foreach ([...array_fill(0, 6, 1), ...array_fill(0, 6, 2), ...array_fill(0, 4, 3)] as $i => $difficulty) {
        Puzzle::query()->create([
            'game' => Game::Quickfire, 'source' => PuzzleSource::Authored, 'status' => PuzzleStatus::Published,
            'content' => ['question' => "Duel question $i?", 'options' => ['A', 'B', 'C', 'D']],
            'solution' => ['answer_index' => 0],
            'difficulty' => $difficulty,
        ]);
    }

    $duel = startDuel($this->a, $this->b);

    $asked = [];
    foreach ([$this->a, $this->b] as $player) {
        $playId = duelPlayOf($duel, $player)->id;
        $this->actingAs($player);
        $game = $this->getJson("/api/games/{$playId}")->assertOk()->json();
        foreach (range(0, 9) as $index) {
            $asked[$player->id][] = $game['rounds']['quickfire']['view']['question'];
            $game = play($playId, 'quickfire/answer', ['index' => $index, 'option' => 0])->assertOk()->json();
        }
    }

    $puzzles = puzzlesOf(duelPlayOf($duel, $this->a)->id, Game::Quickfire);
    expect($asked[$this->a->id])->toBe($asked[$this->b->id])
        ->and($asked[$this->a->id])->toBe(array_map(fn (Puzzle $p) => $p->content['question'], $puzzles))
        ->and(array_unique($asked[$this->a->id]))->toHaveCount(10)
        ->and(array_map(fn (Puzzle $p) => $p->difficulty, $puzzles))->toBe([1, 1, 1, 1, 2, 2, 2, 2, 3, 3]);
});

it('broadcasts the start to both players', function () {
    Event::fake([VersusDuelChanged::class, VersusInviteChanged::class]);

    $duel = startDuel($this->a, $this->b);

    Event::assertDispatchedTimes(VersusDuelChanged::class, 2);
    $games = [];
    Event::assertDispatched(VersusDuelChanged::class, function (VersusDuelChanged $event) use ($duel, &$games) {
        $state = $event->broadcastWith();
        $games[$event->userId] = $state['game_id'];

        return $state['id'] === $duel->id && $state['status'] === 'active' && $state['result'] === null;
    });
    expect($games)->toBe([
        $this->a->id => duelPlayOf($duel, $this->a)->id,
        $this->b->id => duelPlayOf($duel, $this->b)->id,
    ]);
    // The invite events: created and accepted, to both.
    Event::assertDispatchedTimes(VersusInviteChanged::class, 4);
    Event::assertDispatched(VersusInviteChanged::class, fn ($e) => $e->broadcastWith()['status'] === 'accepted' && $e->broadcastWith()['duel_id'] === $duel->id);
});

it('starts a heartbeat watch for each player, delayed by the heartbeat timeout', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));

    $duel = startDuel($this->a, $this->b);

    Queue::assertPushed(CheckHeartbeat::class, 2);
    $users = [];
    Queue::assertPushed(CheckHeartbeat::class, function (CheckHeartbeat $job) use ($duel, &$users) {
        $users[] = $job->userId;

        return $job->duelId === $duel->id && Carbon::parse($job->delay)->getTimestamp() === now()->addSeconds(10)->getTimestamp();
    });
    expect(collect($users)->sort()->values()->all())->toBe([$this->a->id, $this->b->id]);
});

it('leaves a solo match of either player in progress and resumable', function () {
    $solo = startGame($this->a);

    startDuel($this->a, $this->b);

    $this->actingAs($this->a)->getJson('/api/games/current')->assertOk()->assertJsonPath('id', $solo['id'])->assertJsonPath('mode', 'match');
    expect(Play::query()->findOrFail($solo['id'])->finished_at)->toBeNull();

    // Both can still start and play a solo match while a battle runs.
    $soloB = startGame($this->b);
    $this->actingAs($this->b)->getJson('/api/games/current')->assertOk()->assertJsonPath('id', $soloB['id']);
});

it('does not pick the duel play for GET /api/games/current', function () {
    startDuel($this->a, $this->b);

    $this->actingAs($this->a)->getJson('/api/games/current')->assertNotFound();
});
