<?php

use App\Enums\Game;
use App\Enums\NotificationType;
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

it('does nothing without e2e accounts', function () {
    User::factory()->create();

    $this->artisan('e2e:prune')->expectsOutputToContain('Deleted 0 e2e accounts')->assertSuccessful();
    expect(User::query()->count())->toBe(1);
});
