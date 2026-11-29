<?php

use App\Enums\Game;
use App\Models\Entity;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundPuzzle;
use App\Models\User;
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
