<?php

use App\Accounts\AccountDeleter;
use App\Enums\Game;
use App\Models\Duel;
use App\Models\Guess;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\WordSuggestion;

it('deletes the e2e accounts with everything they played, and nothing else', function () {
    seedContent();
    $puzzles = Puzzle::query()->count();

    $e2e = User::factory()->create(['email' => 'e2e-abc@e2e.test']);
    $game = startGame($e2e);
    play($game['id'], 'steps/guess', ['guess' => 'nobody'])->assertOk();
    WordSuggestion::query()->create(['user_id' => $e2e->id, 'round_id' => playRoundOf($game['id'], Game::LongestWord)->round_id, 'word' => 'XY']);

    $keep = User::factory()->create(['email' => 'someone@e2e.test.example.com']);
    $kept = startGame($keep);
    play($kept['id'], 'steps/guess', ['guess' => 'nobody'])->assertOk();

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 1 e2e account')->assertSuccessful();

    expect(User::withTrashed()->pluck('id')->all())->toBe([$keep->id])
        ->and(Play::query()->pluck('id')->all())->toBe([$kept['id']])
        ->and(RoundSet::query()->count())->toBe(1)
        ->and(Round::query()->count())->toBe(5)
        ->and(Guess::query()->count())->toBe(1)
        ->and(WordSuggestion::query()->count())->toBe(0)
        ->and(Puzzle::query()->count())->toBe($puzzles);
});

it('does nothing without e2e accounts', function () {
    User::factory()->create();

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 0 e2e accounts')->assertSuccessful();
    expect(User::query()->count())->toBe(1);
});

it('hard deletes an e2e account a player deleted, with its duels', function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF), as in AccountTest.
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    config(['session.driver' => 'database']);
    $e2e = User::factory()->create(['email' => 'e2e-x@e2e.test', 'password' => 'secret123']);
    $other = User::factory()->create(['email' => 'other@example.com']);
    $duel = accountDuel($e2e, $other, $e2e);
    $otherPlay = Play::query()->where('round_set_id', $duel->round_set_id)->where('user_id', $other->id)->sole();

    $this->actingAs($e2e);
    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();
    expect(User::withTrashed()->findOrFail($e2e->id)->email)->toBe("deleted-{$e2e->id}@e2e.test");

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 1 e2e account')->assertSuccessful();

    expect(User::withTrashed()->find($e2e->id))->toBeNull()
        ->and(Duel::query()->find($duel->id))->toBeNull()
        ->and(Play::query()->where('user_id', $e2e->id)->count())->toBe(0)
        ->and(User::onlyTrashed()->where('email', 'like', '%@e2e.test')->count())->toBe(0)
        ->and(User::withTrashed()->where('email', 'like', '%@e2e.test')->count())->toBe(0)
        ->and(User::withTrashed()->pluck('id')->all())->toBe([$other->id])
        ->and(Play::query()->pluck('id')->all())->toBe([$otherPlay->id]);
});

it('hard deletes an e2e account in another letter case a player deleted', function () {
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    config(['session.driver' => 'database']);
    $e2e = User::factory()->create(['email' => 'Foo-7@E2E.Test', 'password' => 'secret123']);

    $this->actingAs($e2e);
    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();
    expect(User::withTrashed()->findOrFail($e2e->id)->email)->toBe("deleted-{$e2e->id}@e2e.test");

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 1 e2e account')->assertSuccessful();

    expect(User::withTrashed()->find($e2e->id))->toBeNull();
});

it('leaves a deleted non-e2e account alone', function () {
    $sam = User::factory()->create(['email' => 'sam@example.com']);
    app(AccountDeleter::class)->delete($sam);

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 0 e2e accounts')->assertSuccessful();

    $kept = User::withTrashed()->find($sam->id);
    expect($kept)->not->toBeNull()
        ->and($kept->trashed())->toBeTrue()
        ->and($kept->email)->toBe("deleted-{$sam->id}");
});
