<?php

use App\Enums\DuelStatus;
use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Models\Duel;
use App\Models\Entity;
use App\Models\Guess;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundPuzzle;
use App\Models\RoundSet;
use App\Models\User;
use App\Versus\VersusService;
use Database\Seeders\PrototypeContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/** Seeds the real game content (the prototype's data). */
function seedContent(): void
{
    app(PrototypeContentSeeder::class)->run();
}

/** A logged-in player with a new game; returns the game JSON. */
function startGame(?User $user = null): array
{
    $user ??= User::factory()->create();
    test()->actingAs($user);

    return test()->postJson('/api/games')->assertCreated()->json();
}

/** A logged-in player with a new single play of one game (its API key); returns the game JSON. */
function startSingle(string $key, ?User $user = null): array
{
    $user ??= User::factory()->create();
    test()->actingAs($user);

    return test()->postJson('/api/single-games', ['game' => $key])->assertCreated()->json();
}

function playRoundOf(int $playId, Game $game): PlayRound
{
    return PlayRound::query()
        ->where('play_id', $playId)
        ->whereHas('round', fn ($q) => $q->where('game', $game))
        ->with('round')
        ->firstOrFail();
}

/**
 * The puzzles of a play's round, in round order.
 *
 * @return list<Puzzle>
 */
function puzzlesOf(int $playId, Game $game): array
{
    return playRoundOf($playId, $game)->round->roundPuzzles()->with('puzzle')->get()
        ->map(fn (RoundPuzzle $rp) => $rp->puzzle)->values()->all();
}

function puzzleOf(int $playId, Game $game): Puzzle
{
    return puzzlesOf($playId, $game)[0];
}

/**
 * Every accepted spelling of an entity answer, as norm() gives it.
 *
 * @return list<string>
 */
function aliasesOf(int $entityId): array
{
    return Entity::query()->findOrFail($entityId)->aliases()->pluck('alias_norm')->all();
}

/** Finishes a new game for the user with the given number (0 to 10) of right Quickfire answers: 10 points each. */
function finishGameWithRightAnswers(User $user, int $right): int
{
    $game = startGame($user);
    foreach (array_slice(puzzlesOf($game['id'], Game::Quickfire), 0, $right) as $i => $puzzle) {
        play($game['id'], 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']])->assertOk();
    }
    play($game['id'], 'finish')->assertOk();

    return $game['id'];
}

/**
 * @param  array<string, mixed>  $state
 */
function setState(int $playId, Game $game, array $state): void
{
    $round = playRoundOf($playId, $game);
    $round->state = array_replace($round->state ?? [], $state);
    $round->save();
}

function play(int $playId, string $path, array $data = []): TestResponse
{
    return test()->postJson("/api/games/{$playId}/{$path}", $data);
}

/**
 * A finished duel on its own round set (Quickfire and Step by Step), created row by row: per player a finished play
 * with a total, per round a play round with a state, a score and one guess. winner null is a draw.
 */
function accountDuel(User $challenger, User $opponent, ?User $winner): Duel
{
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    $rounds = [
        Round::query()->create(['round_set_id' => $set->id, 'game' => Game::Quickfire, 'position' => 1]),
        Round::query()->create(['round_set_id' => $set->id, 'game' => Game::StepByStep, 'position' => 2]),
    ];

    foreach ([$challenger, $opponent] as $p => $player) {
        $scores = $p === 0 ? [30, 20] : [10, 15];
        $play = Play::query()->create([
            'user_id' => $player->id, 'round_set_id' => $set->id, 'started_at' => now()->subMinutes(10),
            'finished_at' => now()->subMinute(), 'total_score' => array_sum($scores),
        ]);
        foreach ($rounds as $r => $round) {
            $playRound = PlayRound::query()->create([
                'play_id' => $play->id, 'round_id' => $round->id, 'state' => ['player' => $player->id, 'round' => $r],
                'score' => $scores[$r], 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(2),
            ]);
            Guess::query()->create([
                'play_round_id' => $playRound->id, 'target' => $round->game === Game::Quickfire ? 'q:1' : 'step:1',
                'input' => "Answer {$player->id}", 'input_norm' => "answer {$player->id}", 'accepted' => true,
                'points' => $scores[$r],
            ]);
        }
    }

    return Duel::query()->create([
        'round_set_id' => $set->id, 'challenger_id' => $challenger->id, 'opponent_id' => $opponent->id,
        'status' => DuelStatus::Finished, 'winner_id' => $winner?->id,
    ]);
}

/**
 * A running battle: the challenger challenges the opponent (online) and the opponent accepts. Seeds the content
 * when there is none. Plays through the service, so the jobs and events are the real ones (the sync queue runs a
 * delayed job at once, and it changes nothing before its deadline).
 */
function startDuel(User $challenger, User $opponent): Duel
{
    if (Puzzle::query()->doesntExist()) {
        seedContent();
    }
    test()->presence->online($opponent->id);
    $service = app(VersusService::class);
    $invite = $service->challenge($challenger, (string) $opponent->id);

    return $service->accept($invite, $opponent);
}

/** The play of one player on a duel's round set. */
function duelPlayOf(Duel $duel, User $user): Play
{
    return Play::query()->where('round_set_id', $duel->round_set_id)->where('user_id', $user->id)->firstOrFail();
}

/** Runs a queued job the way the worker does (its handle() with the container's arguments); queue calls are faked. */
function runJob(object $job): object
{
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

/** The seconds a job released itself for, or null when it did not release. */
function releasedFor(object $job): ?int
{
    return $job->job->isReleased() ? (int) $job->job->releaseDelay : null;
}

/** The user answers the first $right Quickfire questions of the duel right (10 points each). */
function duelScore(Duel $duel, User $user, int $right): void
{
    $play = duelPlayOf($duel, $user);
    test()->actingAs($user);
    foreach (array_slice(puzzlesOf($play->id, Game::Quickfire), 0, $right) as $i => $puzzle) {
        play($play->id, 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']])->assertOk();
    }
}

/** The user opens Full Time: their play finishes with the score it has. */
function duelFinish(Duel $duel, User $user): void
{
    test()->actingAs($user);
    play(duelPlayOf($duel, $user)->id, 'finish')->assertOk();
}
