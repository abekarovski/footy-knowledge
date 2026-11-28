<?php

use App\Enums\Game;
use App\Enums\SuggestionStatus;
use App\Game\Rounds\LongestWordRound;
use App\Game\Support\Dictionary;
use App\Models\Guess;
use App\Models\WordSuggestion;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    // A known board: STRIKER (in the list), TRIBE (not in the list).
    $this->letters = mb_str_split('STRIKERBOAXZ');
    $round = playRoundOf($this->id, Game::LongestWord)->round;
    $round->payload = ['letters' => $this->letters];
    $round->secret = ['seed_word' => 'STRIKER', 'best_word' => app(Dictionary::class)->bestWord($this->letters)];
    $round->save();
});

function lw(array $game): array
{
    return $game['rounds']['longest_word'];
}

it('draws 12 letters around a 7 to 10 letter word from the lexicon', function () {
    $round = app(LongestWordRound::class);
    $dictionary = app(Dictionary::class);
    foreach (range(1, 40) as $_) {
        ['letters' => $letters, 'seed_word' => $seed, 'best_word' => $best] = $round->draw();
        expect($letters)->toHaveCount(12)->each->toMatch('/^[A-Z]$/')
            ->and(mb_strlen($seed))->toBeGreaterThanOrEqual(7)->toBeLessThanOrEqual(10)
            ->and($dictionary->has($seed))->toBeTrue()
            ->and($dictionary->canMake($seed, $letters))->toBeTrue()
            ->and($best)->toBe($dictionary->bestWord($letters))
            ->and(mb_strlen($best))->toBeGreaterThanOrEqual(mb_strlen($seed));
    }
});

it('stores the letters on the round and the seed and best word in its secret', function () {
    $fresh = startGame();
    $round = playRoundOf($fresh['id'], Game::LongestWord)->round;

    expect($round->payload['letters'])->toHaveCount(12)
        ->and($round->secret['seed_word'])->toBeString()
        ->and($round->secret['best_word'])->toBeString()
        ->and($round->toArray())->not->toHaveKey('secret');
});

it('ignores disabled lexicon words', function () {
    App\Models\LexiconWord::query()->where('word', 'STRIKER')->update(['enabled' => false]);
    app()->forgetInstance(Dictionary::class);

    expect(app(Dictionary::class)->has('STRIKER'))->toBeFalse()
        ->and(app(Dictionary::class)->has('REFEREE'))->toBeTrue();
});

it('shows the board only after Stop and starts a 3 + 60 second clock', function () {
    expect(lw($this->game)['view']['phase'])->toBe('pick')->and(lw($this->game)['view']['bag'])->toBeNull();

    $view = lw(play($this->id, 'longest-word/stop')->assertOk()->json())['view'];
    expect($view['phase'])->toBe('play')
        ->and($view['bag'])->toBe($this->letters)
        ->and($view['play_ends_at'] - $view['stopped_at'])->toBe(12 * 250 + 60_000)
        ->and($view['computer_word'])->toBeNull();

    play($this->id, 'longest-word/stop')->assertConflict();
});

it('scores 2 points a letter for a word in the list and shows the computer word', function () {
    play($this->id, 'longest-word/stop');
    $round = lw(play($this->id, 'longest-word/submit', ['word' => 'striker'])->assertOk()->json());

    expect($round['score'])->toBe(14)
        ->and($round['completed'])->toBeTrue()
        ->and($round['view']['word'])->toBe('STRIKER')
        ->and($round['view']['in_dictionary'])->toBeTrue()
        ->and($round['view']['computer_word'])->toBe(app(Dictionary::class)->bestWord($this->letters));

    $guess = Guess::query()->sole();
    expect($guess->target)->toBe('word')
        ->and($guess->input)->toBe('striker')
        ->and($guess->input_norm)->toBe('STRIKER')
        ->and($guess->accepted)->toBeTrue()
        ->and($guess->points)->toBe(14);

    play($this->id, 'longest-word/accept', ['accept' => true])->assertConflict();
});

it('refuses letters that are not on the board and keeps the clock running', function () {
    play($this->id, 'longest-word/stop');
    play($this->id, 'longest-word/submit', ['word' => 'GOALKEEPER'])
        ->assertUnprocessable()->assertJsonPath('message', 'That word uses letters that aren’t on the board.');

    expect(playRoundOf($this->id, Game::LongestWord)->state['phase'])->toBe('play');
});

it('counts a word outside the list only when the player accepts it, and suggests it for the list', function () {
    play($this->id, 'longest-word/stop');
    $round = lw(play($this->id, 'longest-word/submit', ['word' => 'TRIBE'])->json());
    expect($round['score'])->toBe(0)->and($round['view']['in_dictionary'])->toBeFalse()->and($round['view']['letters_ok'])->toBeTrue();
    expect(Guess::query()->sole()->accepted)->toBeFalse();

    expect(lw(play($this->id, 'longest-word/accept', ['accept' => true])->assertOk()->json())['score'])->toBe(10);
    $suggestion = WordSuggestion::query()->sole();
    expect($suggestion->word)->toBe('TRIBE')
        ->and($suggestion->user_id)->toBe(auth()->id())
        ->and($suggestion->round_id)->toBe(playRoundOf($this->id, Game::LongestWord)->round_id)
        ->and($suggestion->status)->toBe(SuggestionStatus::Pending);

    expect(lw(play($this->id, 'longest-word/accept', ['accept' => false])->assertOk()->json())['score'])->toBe(0);
    expect(WordSuggestion::query()->count())->toBe(0);
});

it('takes No word as zero', function () {
    play($this->id, 'longest-word/stop');
    $round = lw(play($this->id, 'longest-word/submit', ['word' => null])->assertOk()->json());

    expect($round['score'])->toBe(0)->and($round['completed'])->toBeTrue()->and($round['view']['word'])->toBe('');
    play($this->id, 'longest-word/accept', ['accept' => true])->assertConflict();
});

it('accepts a submit within the grace period', function () {
    play($this->id, 'longest-word/stop');
    $this->travel(63 + 2)->seconds();

    expect(lw(play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertOk()->json())['score'])->toBe(14);
});

it('ends the round with no word once the clock and grace are over', function () {
    play($this->id, 'longest-word/stop');
    $this->travel(63 + 4)->seconds();

    $round = lw($this->getJson("/api/games/{$this->id}")->assertOk()->json());
    expect($round['view']['phase'])->toBe('done')->and($round['view']['word'])->toBe('')->and($round['completed'])->toBeTrue();

    play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertConflict();
});

it('refuses a submit before Stop', function () {
    play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertConflict();
});

it('validates the input', function () {
    play($this->id, 'longest-word/stop');
    play($this->id, 'longest-word/submit', [])->assertUnprocessable()->assertJsonValidationErrors('word');
    play($this->id, 'longest-word/submit', ['word' => '123'])->assertUnprocessable()->assertJsonPath('message', 'Type a word, or choose No word.');
    play($this->id, 'longest-word/accept', [])->assertUnprocessable()->assertJsonValidationErrors('accept');
});
