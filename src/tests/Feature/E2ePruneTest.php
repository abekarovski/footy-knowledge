<?php

use App\Enums\Game;
use App\Enums\IdentityProvider;
use App\Models\Guess;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\UserIdentity;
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

    expect(User::query()->pluck('id')->all())->toBe([$keep->id])
        ->and(Play::query()->pluck('id')->all())->toBe([$kept['id']])
        ->and(RoundSet::query()->count())->toBe(1)
        ->and(Round::query()->count())->toBe(5)
        ->and(Guess::query()->count())->toBe(1)
        ->and(WordSuggestion::query()->count())->toBe(0)
        ->and(Puzzle::query()->count())->toBe($puzzles);
});

it('deletes the linked Google identities of the e2e accounts and keeps the others', function () {
    $e2e = User::factory()->withoutPassword()->create(['email' => 'e2e-google@e2e.test']);
    UserIdentity::query()->create(['user_id' => $e2e->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => 'sub-e2e']);
    $keep = User::factory()->create(['email' => 'someone@example.com']);
    $kept = UserIdentity::query()->create(['user_id' => $keep->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => 'sub-keep']);

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 1 e2e account')->assertSuccessful();

    expect(User::query()->pluck('id')->all())->toBe([$keep->id])
        ->and(UserIdentity::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('does nothing without e2e accounts', function () {
    User::factory()->create();

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 0 e2e accounts')->assertSuccessful();
    expect(User::query()->count())->toBe(1);
});
