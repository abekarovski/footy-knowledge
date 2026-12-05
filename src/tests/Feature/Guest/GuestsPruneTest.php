<?php

use App\Accounts\AccountDeleter;
use App\Enums\Game;
use App\Models\Guess;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\WordSuggestion;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-05 12:00:00'));
});

/** Sets when the guest was last seen, the way a request does (no model events, updated_at untouched). */
function guestLastSeen(User $guest, int $daysAgo): void
{
    DB::table('users')->where('id', $guest->id)->update(['last_seen_at' => now()->subDays($daysAgo)]);
}

/** A match of the user with one guess in it; returns the play id. */
function guestPlayedMatch(User $user): int
{
    $game = startGame($user);
    play($game['id'], 'steps/guess', ['guess' => 'nobody'])->assertOk();

    return $game['id'];
}

it('deletes guests not seen for 30 days with everything they played, and nothing else', function () {
    seedContent();
    $old = User::factory()->guest()->create();
    $recent = User::factory()->guest()->create();
    $account = User::factory()->create();
    $deleted = User::factory()->create();
    $oldPlay = guestPlayedMatch($old);
    WordSuggestion::query()->create(['user_id' => $old->id, 'round_id' => playRoundOf($oldPlay, Game::LongestWord)->round_id, 'word' => 'XY']);
    $kept = [guestPlayedMatch($recent), guestPlayedMatch($account)];
    app(AccountDeleter::class)->delete($deleted);
    guestLastSeen($old, 31);
    guestLastSeen($recent, 29);
    // An account is never pruned, whatever its column says.
    guestLastSeen($account, 400);
    guestLastSeen($deleted, 400);

    $this->artisan('guests:prune')->expectsOutputToContain('Deleted 1 guest player.')->assertSuccessful();

    expect(User::withTrashed()->orderBy('id')->pluck('id')->all())->toBe([$recent->id, $account->id, $deleted->id])
        ->and(Play::query()->orderBy('id')->pluck('id')->all())->toBe($kept)
        ->and(RoundSet::query()->count())->toBe(2)
        ->and(PlayRound::query()->count())->toBe(10)
        ->and(Guess::query()->count())->toBe(2)
        ->and(WordSuggestion::query()->count())->toBe(0);
});

it('prints the count of every guest it deletes', function () {
    foreach (User::factory()->guest()->count(2)->create() as $guest) {
        guestLastSeen($guest, 45);
    }

    $this->artisan('guests:prune')->expectsOutputToContain('Deleted 2 guest players.')->assertSuccessful();
    $this->artisan('guests:prune')->expectsOutputToContain('Deleted 0 guest players.')->assertSuccessful();

    expect(User::query()->count())->toBe(0);
});

it('is scheduled daily, in maintenance mode too', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('guests:prune')->assertSuccessful();

    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (Event $event) => str_contains((string) $event->command, 'guests:prune'),
    ));
    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 0 * * *')
        ->and($events[0]->evenInMaintenanceMode)->toBeTrue();
});
