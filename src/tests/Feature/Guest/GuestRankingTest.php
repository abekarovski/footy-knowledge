<?php

use App\Enums\Game;
use App\Models\Play;
use App\Models\User;

beforeEach(function () {
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    seedContent();
});

/** A finished Quickfire single play of the user with the given number of right answers; returns the play id. */
function guestQuickfireSingle(User $user, int $right): int
{
    $game = startSingle('quickfire', $user);
    foreach (array_slice(puzzlesOf($game['id'], Game::Quickfire), 0, $right) as $i => $puzzle) {
        play($game['id'], 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']])->assertOk();
    }
    play($game['id'], 'finish')->assertOk();

    return $game['id'];
}

/** @return list<int> the play ids on a board, as the viewer reads it */
function guestBoardIds(User $viewer, string $uri): array
{
    return array_column(test()->actingAs($viewer)->getJson($uri)->assertOk()->json('data'), 'game_id');
}

it('keeps a guest match off the leaderboard for every viewer', function () {
    $guest = User::factory()->guest()->create();
    $account = User::factory()->create();
    $guestMatch = finishGameWithRightAnswers($guest, 3);
    $accountMatch = finishGameWithRightAnswers($account, 1);

    expect(Play::query()->findOrFail($guestMatch)->total_score)->toBe(30)
        ->and(Play::query()->findOrFail($guestMatch)->ranked)->toBeFalse()
        ->and(Play::query()->findOrFail($accountMatch)->ranked)->toBeTrue()
        ->and(guestBoardIds($account, '/api/leaderboard'))->toBe([$accountMatch])
        ->and(guestBoardIds($guest, '/api/leaderboard'))->toBe([$accountMatch]);
});

it('keeps a guest single play off the game leaderboard for every viewer', function () {
    $guest = User::factory()->guest()->create();
    $account = User::factory()->create();
    $guestPlay = guestQuickfireSingle($guest, 3);
    $accountPlay = guestQuickfireSingle($account, 1);

    expect(Play::query()->findOrFail($guestPlay)->ranked)->toBeFalse()
        ->and(Play::query()->findOrFail($accountPlay)->ranked)->toBeTrue()
        ->and(guestBoardIds($account, '/api/single-games/quickfire/leaderboard'))->toBe([$accountPlay])
        ->and(guestBoardIds($guest, '/api/single-games/quickfire/leaderboard'))->toBe([$accountPlay]);
});

it('counts an unranked play in the player\'s own best and history', function () {
    $guest = User::factory()->guest()->create();
    $id = guestQuickfireSingle($guest, 3);

    $this->actingAs($guest)->getJson('/api/single-games/quickfire')->assertOk()
        ->assertJsonPath('played', 1)
        ->assertJsonPath('best', 30)
        ->assertJsonPath('history.0.id', $id);
});

it('keeps an account\'s unranked play off both boards and in its own results', function () {
    $account = User::factory()->create();
    $match = finishGameWithRightAnswers($account, 2);
    $single = guestQuickfireSingle($account, 3);
    Play::query()->whereKey([$match, $single])->update(['ranked' => false]);

    expect(guestBoardIds($account, '/api/leaderboard'))->toBe([])
        ->and(guestBoardIds($account, '/api/single-games/quickfire/leaderboard'))->toBe([]);
    $this->getJson('/api/me/games')->assertOk()->assertJsonPath('data.0.id', $match);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 1)->assertJsonPath('best', 20);
    $this->getJson('/api/single-games/quickfire')->assertOk()->assertJsonPath('best', 30);
});

it('leaves guests out of the players an account is compared with', function () {
    $best = User::factory()->create();
    $other = User::factory()->create();
    finishGameWithRightAnswers($best, 5);
    finishGameWithRightAnswers($other, 2);
    $percentile = fn (): ?int => $this->actingAs($best)->getJson('/api/me/stats')->assertOk()->json('percentile');
    expect($percentile())->toBe(50);

    finishGameWithRightAnswers(User::factory()->guest()->create(), 0);

    expect($percentile())->toBe(50);
});
