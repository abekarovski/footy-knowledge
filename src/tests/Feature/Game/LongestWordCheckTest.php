<?php

use App\Enums\Game;
use App\Events\Realtime\VersusDuelChanged;
use App\Game\Support\Dictionary;
use App\Models\Guess;
use App\Models\User;
use App\Models\WordSuggestion;
use App\Versus\VersusService;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    // A known board: STRIKER (in the list), TRIBE (not in the list), GOAL (in the list, G is not on the board).
    $this->letters = mb_str_split('STRIKERBOAXZ');
    $round = playRoundOf($this->id, Game::LongestWord)->round;
    $round->payload = ['letters' => $this->letters];
    $round->secret = ['seed_word' => 'STRIKER', 'best_word' => app(Dictionary::class)->bestWord($this->letters)];
    $round->save();
    play($this->id, 'longest-word/stop')->assertOk();
});

it('answers yes for a word on the board and in the list', function () {
    play($this->id, 'longest-word/check', ['word' => 'STRIKER'])
        ->assertOk()->assertExactJson(['ok' => true, 'reason' => null]);
    play($this->id, 'longest-word/check', ['word' => 'striker'])
        ->assertOk()->assertExactJson(['ok' => true, 'reason' => null]);
});

it('answers board before list', function () {
    play($this->id, 'longest-word/check', ['word' => 'GOAL'])
        ->assertOk()->assertExactJson(['ok' => false, 'reason' => 'board']);
    play($this->id, 'longest-word/check', ['word' => 'TRIBE'])
        ->assertOk()->assertExactJson(['ok' => false, 'reason' => 'list']);
});

it('changes nothing', function () {
    $before = playRoundOf($this->id, Game::LongestWord)->state;

    foreach (['STRIKER', 'GOAL', 'TRIBE'] as $word) {
        play($this->id, 'longest-word/check', ['word' => $word])->assertOk();
    }

    $round = playRoundOf($this->id, Game::LongestWord);
    expect($round->state)->toBe($before)
        ->and($round->score)->toBe(0)
        ->and(Guess::query()->count())->toBe(0)
        ->and(WordSuggestion::query()->count())->toBe(0)
        ->and(App\Models\Play::query()->findOrFail($this->id)->isFinished())->toBeFalse();

    $submitted = play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertOk()->json();
    expect($submitted['rounds']['longest_word']['score'])->toBe(14);
});

it('gives away no word', function () {
    $secret = playRoundOf($this->id, Game::LongestWord)->round->secret;

    foreach (['STRIKER', 'GOAL', 'TRIBE'] as $word) {
        $response = play($this->id, 'longest-word/check', ['word' => $word])->assertOk();
        expect(array_keys($response->json()))->toBe(['ok', 'reason'])
            ->and($response->getContent())->not->toContain($secret['seed_word'], $secret['best_word']);
    }
});

it('is for the owner only', function () {
    $this->actingAs(User::factory()->create());

    play($this->id, 'longest-word/check', ['word' => 'STRIKER'])->assertForbidden();
});

it('is open to a guest', function () {
    $guest = User::factory()->guest()->create();
    $game = startGame($guest);
    $round = playRoundOf($game['id'], Game::LongestWord)->round;
    $round->payload = ['letters' => $this->letters];
    $round->save();
    play($game['id'], 'longest-word/stop')->assertOk();

    play($game['id'], 'longest-word/check', ['word' => 'STRIKER'])
        ->assertOk()->assertExactJson(['ok' => true, 'reason' => null]);
});

it('refuses a check before Stop', function () {
    $game = startGame();

    play($game['id'], 'longest-word/check', ['word' => 'STRIKER'])
        ->assertConflict()->assertExactJson(['message' => 'The round is over.']);
});

it('refuses a check once the clock and the grace period are over, without ending the round', function () {
    setState($this->id, Game::LongestWord, ['play_ends_at' => now()->getTimestampMs() - 3001]);

    play($this->id, 'longest-word/check', ['word' => 'STRIKER'])
        ->assertConflict()->assertExactJson(['message' => 'The round is over.']);

    expect(playRoundOf($this->id, Game::LongestWord)->state['phase'])->toBe('play');
});

it('refuses a check on a finished game', function () {
    play($this->id, 'finish')->assertOk();

    play($this->id, 'longest-word/check', ['word' => 'STRIKER'])
        ->assertConflict()->assertExactJson(['message' => 'This game is finished. Start a new one.']);
});

it('refuses a check after a word is locked', function () {
    play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertOk();

    play($this->id, 'longest-word/check', ['word' => 'STRIKER'])
        ->assertConflict()->assertExactJson(['message' => 'The round is over.']);
});

it('refuses a check on a declared battle', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $duel = startDuel($a, $b);
    $playB = duelPlayOf($duel, $b);
    app(VersusService::class)->forfeit($a);

    $this->actingAs($b);
    play($playB->id, 'longest-word/check', ['word' => 'STRIKER'])
        ->assertConflict()->assertExactJson(['message' => 'This battle is over.']);
});

it('sends no battle event', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $duel = startDuel($a, $b);
    $playA = duelPlayOf($duel, $a);
    $this->actingAs($a);
    play($playA->id, 'longest-word/stop')->assertOk();
    $before = $duel->fresh()->toArray();

    Event::fake([VersusDuelChanged::class]);
    play($playA->id, 'longest-word/check', ['word' => 'STRIKER'])->assertOk();

    Event::assertNotDispatched(VersusDuelChanged::class);
    expect($duel->fresh()->toArray())->toBe($before);
});

it('validates the word', function (mixed $word) {
    $data = $word === 'missing' ? [] : ['word' => $word];

    play($this->id, 'longest-word/check', $data)->assertUnprocessable()->assertJsonValidationErrors('word');
})->with([
    'missing' => 'missing',
    'empty' => '',
    'hyphen' => 'GO-AL',
    'digit' => 'GOAL1',
    'space' => 'G O',
    'accent' => 'ÉCLAIR',
    'too long' => 'ABCDEFGHIJKLM',
    'array' => [['GOAL']],
]);

it('throttles checks to 30 a minute per player', function () {
    foreach (range(1, 30) as $_) {
        play($this->id, 'longest-word/check', ['word' => 'STRIKER'])->assertOk();
    }
    play($this->id, 'longest-word/check', ['word' => 'STRIKER'])->assertTooManyRequests();

    // Another player has a limit of their own.
    $other = startGame();
    play($other['id'], 'longest-word/stop')->assertOk();
    play($other['id'], 'longest-word/check', ['word' => 'GOAL'])->assertOk();
});
