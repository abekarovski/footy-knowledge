<?php

use App\Accounts\AccountDeleter;
use App\Enums\DuelInviteStatus;
use App\Enums\DuelStatus;
use App\Enums\Game;
use App\Enums\IdentityProvider;
use App\Enums\NotificationType;
use App\Enums\RoundSetKind;
use App\Models\Duel;
use App\Models\DuelInvite;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\Guess;
use App\Models\Notification;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\UserIdentity;
use App\Models\WordSuggestion;
use App\Notifications\Notifier;

it('deletes the e2e accounts with everything they played, and nothing else', function () {
    seedContent();
    $puzzles = Puzzle::query()->count();

    $e2e = User::factory()->create(['email' => 'e2e-abc@e2e.test']);
    $game = startGame($e2e);
    play($game['id'], 'steps/guess', ['guess' => 'nobody'])->assertOk();
    WordSuggestion::query()->create(['user_id' => $e2e->id, 'round_id' => playRoundOf($game['id'], Game::LongestWord)->round_id, 'word' => 'XY']);

    app(Notifier::class)->send($e2e, NotificationType::Test);

    $keep = User::factory()->create(['email' => 'someone@e2e.test.example.com']);
    $kept = startGame($keep);
    $keptNotification = app(Notifier::class)->send($keep, NotificationType::Test);
    play($kept['id'], 'steps/guess', ['guess' => 'nobody'])->assertOk();

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 1 e2e account')->assertSuccessful();

    expect(User::withTrashed()->pluck('id')->all())->toBe([$keep->id])
        ->and(Play::query()->pluck('id')->all())->toBe([$kept['id']])
        ->and(RoundSet::query()->count())->toBe(1)
        ->and(Round::query()->count())->toBe(5)
        ->and(Guess::query()->count())->toBe(1)
        ->and(WordSuggestion::query()->count())->toBe(0)
        ->and(Notification::query()->pluck('id')->all())->toBe([$keptNotification->id])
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

it('deletes the friend rows of the e2e accounts without a foreign key error, and keeps the others', function () {
    $e2e = User::factory()->create(['email' => 'e2e-abc@e2e.test']);
    $friend = User::factory()->create(['email' => 'e2e-def@e2e.test']);
    $ana = User::factory()->create(['email' => 'ana@example.com']);
    $bo = User::factory()->create(['email' => 'bo@example.com']);
    $pair = fn (User $a, User $b) => array_combine(['user_one_id', 'user_two_id'], Friendship::pair($a->id, $b->id));

    Friendship::query()->create($pair($e2e, $friend));
    Friendship::query()->create($pair($ana, $e2e));
    FriendRequest::query()->create(['sender_id' => $e2e->id, 'receiver_id' => $bo->id]);
    FriendRequest::query()->create(['sender_id' => $ana->id, 'receiver_id' => $friend->id]);
    $kept = Friendship::query()->create($pair($ana, $bo));
    $keptRequest = FriendRequest::query()->create(['sender_id' => $bo->id, 'receiver_id' => $ana->id]);

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 2 e2e accounts')->assertSuccessful();

    expect(User::query()->orderBy('id')->pluck('id')->all())->toBe([$ana->id, $bo->id])
        ->and(Friendship::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(FriendRequest::query()->pluck('id')->all())->toBe([$keptRequest->id]);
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

it('hard deletes the invites and the forfeits of an e2e account with the account', function () {
    seedContent();
    $e2e = User::factory()->create(['email' => 'e2e-v@e2e.test']);
    $other = User::factory()->create(['email' => 'other@example.com']);
    $third = User::factory()->create(['email' => 'third@example.com']);
    test()->presence->online($other->id, $third->id);
    $versus = app(App\Versus\VersusService::class);

    // An accepted invite (with its battle, forfeited by the e2e account), a withdrawn and a pending one.
    $duel = startDuel($e2e, $other);
    $versus->forfeit($e2e);
    $versus->cancel($versus->challenge($e2e, (string) $other->id), $e2e);
    $versus->challenge($e2e, (string) $other->id);
    // A battle of two other players that only names the e2e account as forfeiter (the foreign key must not block).
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    $odd = Duel::query()->create([
        'round_set_id' => $set->id, 'challenger_id' => $other->id, 'opponent_id' => $third->id,
        'status' => DuelStatus::Finished, 'forfeited_by' => $e2e->id,
    ]);
    // A Rematch invite between the two others that points at the battle being deleted.
    $keep = DuelInvite::query()->create([
        'challenger_id' => $third->id, 'opponent_id' => $other->id, 'status' => DuelInviteStatus::Declined,
        'expires_at' => now(), 'rematch_of_duel_id' => $duel->id,
    ]);

    $this->artisan('e2e:prune')->assertSuccessful();

    expect(User::withTrashed()->find($e2e->id))->toBeNull()
        ->and(DuelInvite::query()->where('challenger_id', $e2e->id)->orWhere('opponent_id', $e2e->id)->count())->toBe(0)
        ->and(Duel::query()->find($duel->id))->toBeNull()
        ->and(Duel::query()->find($odd->id))->toBeNull()
        ->and($keep->fresh()->rematch_of_duel_id)->toBeNull()
        ->and(User::withTrashed()->pluck('id')->sort()->values()->all())->toBe([$other->id, $third->id]);
});
