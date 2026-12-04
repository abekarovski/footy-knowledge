<?php

use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleStatus;
use App\Game\Support\Dictionary;
use App\Models\Duel;
use App\Models\DuelInvite;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\User;
use App\Versus\VersusService;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->c = User::factory()->create(['name' => 'Cat Gamma']);
    $this->versus = app(VersusService::class);
});

function puzzleIdsOf(Duel $duel, User $user, Game $game): array
{
    return array_map(fn ($p) => $p->id, puzzlesOf(duelPlayOf($duel, $user)->id, $game));
}

it('starts the Rematch on new puzzles where it can and on a full set where it cannot', function () {
    $first = startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);

    $id = $this->actingAs($this->a)->postJson("/api/versus/duels/{$first->id}/rematch")->assertCreated()->json('id');
    $second = $this->versus->accept(DuelInvite::query()->findOrFail($id), $this->b);

    // The fixture has 2 Connections, 2 Step by Step and 2 Associations puzzles: the Rematch takes the other one.
    foreach ([Game::Connections, Game::StepByStep, Game::Associations] as $game) {
        $before = puzzleIdsOf($first, $this->a, $game);
        $after = puzzleIdsOf($second, $this->a, $game);
        expect($after)->toHaveCount(1)->and($after)->not->toBe($before);
    }
    // Quickfire has exactly the 10 puzzles one round needs: no other ones exist, so it is a fresh pick of the same 10.
    $quick = puzzleIdsOf($second, $this->a, Game::Quickfire);
    expect($quick)->toHaveCount(10)
        ->and(collect($quick)->unique()->count())->toBe(10)
        ->and($second->id)->not->toBe($first->id)
        ->and($second->round_set_id)->not->toBe($first->round_set_id)
        ->and(DuelInvite::query()->findOrFail($id)->rematch_of_duel_id)->toBe($first->id)
        ->and(puzzleIdsOf($second, $this->b, Game::Quickfire))->toBe($quick);
});

it('leaves out a category whose only Connections puzzle is the previous battle\'s', function () {
    $puzzles = Puzzle::query()->where('game', Game::Connections)->orderBy('id')->get();
    expect($puzzles)->toHaveCount(2);
    $puzzles[0]->update(['category' => PuzzleCategory::ClubStadium]);
    $puzzles[1]->update(['category' => PuzzleCategory::PlayerNationalTeam]);

    $duel = startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);
    for ($i = 0; $i < 6; $i++) {
        $before = puzzleIdsOf($duel, $this->a, Game::Connections);
        $duel = $this->versus->accept($this->versus->challenge($this->a, (string) $this->b->id, $duel), $this->b);
        $this->versus->forfeit($this->a);
        expect(puzzleIdsOf($duel, $this->a, Game::Connections))->toHaveCount(1)->not->toBe($before);
    }
});

it('repeats the previous Connections puzzle when there is no other one', function () {
    [$only, $other] = Puzzle::query()->where('game', Game::Connections)->orderBy('id')->get()->all();
    $only->update(['category' => PuzzleCategory::ClubStadium]);
    $other->update(['status' => PuzzleStatus::Retired]);

    $first = startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);
    $second = $this->versus->accept($this->versus->challenge($this->a, (string) $this->b->id, $first), $this->b);

    expect(puzzleIdsOf($second, $this->a, Game::Connections))->toBe([$only->id]);
});

it('draws another Longest Word seed word when the lexicon has one', function () {
    $words = array_filter(app(Dictionary::class)->words(), fn ($w) => mb_strlen($w) >= 7 && mb_strlen($w) <= 10);
    expect(count($words))->toBeGreaterThan(1);
    $first = startDuel($this->a, $this->b);
    $seed = Round::query()->where('round_set_id', $first->round_set_id)->where('game', Game::LongestWord)->sole()->secret['seed_word'];
    $this->versus->forfeit($this->a);

    for ($i = 0; $i < 5; $i++) {
        $invite = $this->versus->challenge($this->a, (string) $this->b->id, $first);
        $second = $this->versus->accept($invite, $this->b);
        $next = Round::query()->where('round_set_id', $second->round_set_id)->where('game', Game::LongestWord)->sole()->secret['seed_word'];
        expect($next)->not->toBe($seed);
        $this->versus->forfeit($this->a);
    }
});

it('refuses a Rematch by a third player and of a duel that is still running', function () {
    $duel = startDuel($this->a, $this->b);

    $this->actingAs($this->c)->postJson("/api/versus/duels/{$duel->id}/rematch")->assertForbidden();
    $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")
        ->assertConflict()->assertExactJson(['message' => 'You are in a battle.']);

    expect(DuelInvite::query()->count())->toBe(1);
});

it('allows a Rematch by either player', function () {
    $duel = startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);
    $this->presence->online($this->a->id);

    $response = $this->actingAs($this->b)->postJson("/api/versus/duels/{$duel->id}/rematch")->assertCreated();

    expect($response->json('role'))->toBe('challenger')
        ->and($response->json('challenger.id'))->toBe($this->b->id)
        ->and($response->json('opponent.id'))->toBe($this->a->id)
        ->and(array_keys($response->json()))->toBe(['id', 'status', 'role', 'challenger', 'opponent', 'expires_at_ms', 'duel_id', 'now']);
});

it('answers No player found for a Rematch against a deleted account', function () {
    $duel = startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);
    $this->b->delete();

    $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")
        ->assertNotFound()->assertExactJson(['message' => 'No player found.']);

    expect(DuelInvite::query()->count())->toBe(1);
});

it('refuses a Rematch like any invite: offline, busy, in a battle, challenger in a battle', function () {
    $duel = startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);

    $this->presence->offline($this->b->id);
    $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")
        ->assertConflict()->assertExactJson(['message' => 'Ben Beta is offline.', 'reason' => 'offline']);

    $this->presence->online($this->b->id);
    $this->presence->online($this->c->id);
    $this->versus->challenge($this->c, (string) $this->b->id);
    $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")
        ->assertConflict()->assertExactJson(['message' => 'Ben Beta is busy.', 'reason' => 'busy']);
    $this->versus->cancel(DuelInvite::query()->where('challenger_id', $this->c->id)->sole(), $this->c);

    startDuel($this->b, $this->c);
    $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")
        ->assertConflict()->assertExactJson(['message' => 'Ben Beta is in a battle.', 'reason' => 'battle']);
});

it('allows a Rematch after an abandoned battle', function () {
    $duel = startDuel($this->a, $this->b);
    app(App\Versus\DuelReferee::class)->declare($duel, App\Enums\DuelEndReason::Abandoned);

    $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")->assertCreated();
});
