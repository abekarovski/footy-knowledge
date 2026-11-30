<?php

use App\Enums\Game;
use App\Enums\NotificationType;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\Guess;
use App\Models\Notification;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\RoundSet;
use App\Models\User;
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

    expect(User::query()->pluck('id')->all())->toBe([$keep->id])
        ->and(Play::query()->pluck('id')->all())->toBe([$kept['id']])
        ->and(RoundSet::query()->count())->toBe(1)
        ->and(Round::query()->count())->toBe(5)
        ->and(Guess::query()->count())->toBe(1)
        ->and(WordSuggestion::query()->count())->toBe(0)
        ->and(Notification::query()->pluck('id')->all())->toBe([$keptNotification->id])
        ->and(Puzzle::query()->count())->toBe($puzzles);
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
