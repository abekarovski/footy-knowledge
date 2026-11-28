<?php

use App\Game\RoundType;
use App\Models\GameRound;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/** Seeds the real game content (the original quiz's data). */
function seedContent(): void
{
    (new ContentSeeder)->run();
}

/** A logged-in player with a new game; returns the game JSON. */
function startGame(?User $user = null): array
{
    $user ??= User::factory()->create();
    test()->actingAs($user);

    return test()->postJson('/api/games')->assertCreated()->json();
}

function roundOf(string $gameId, RoundType $type): GameRound
{
    return GameRound::query()->where('game_id', $gameId)->where('type', $type)->firstOrFail();
}

/**
 * @param  array<string, mixed>  $state
 */
function setState(string $gameId, RoundType $type, array $state): void
{
    $round = roundOf($gameId, $type);
    $round->state = array_replace($round->state, $state);
    $round->save();
}

function play(string $gameId, string $path, array $data = []): TestResponse
{
    return test()->postJson("/api/games/{$gameId}/{$path}", $data);
}
