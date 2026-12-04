<?php

use App\Enums\Game;
use App\Enums\LexiconSource;
use App\Enums\SuggestionStatus;
use App\Game\NoContentException;
use App\Game\Rounds\LongestWordRound;
use App\Game\Support\Dictionary;
use App\Models\LexiconWord;
use App\Models\WordSuggestion;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** A 12 letter board that makes both STRIKER and DELPIERO. */
const BOARD_WITH_DELPIERO = 'DELPIEROSTKR';

function longestWordRow(string $word, LexiconSource $source, bool $enabled = true): LexiconWord
{
    return LexiconWord::query()->create([
        'word' => $word, 'display' => $word, 'length' => mb_strlen($word), 'source' => $source, 'enabled' => $enabled,
    ]);
}

function freshDictionary(): Dictionary
{
    app()->forgetInstance(Dictionary::class);

    return app(Dictionary::class);
}

/** A new match whose Longest Word board is BOARD_WITH_DELPIERO, stopped; returns the game's id. */
function stoppedDelPieroBoard(): int
{
    $id = startGame()['id'];
    $round = playRoundOf($id, Game::LongestWord)->round;
    $round->payload = ['letters' => mb_str_split(BOARD_WITH_DELPIERO)];
    $round->secret = ['seed_word' => 'STRIKER', 'best_word' => freshDictionary()->bestWord(mb_str_split(BOARD_WITH_DELPIERO))];
    $round->save();
    play($id, 'longest-word/stop')->assertOk();

    return $id;
}

it('draws the seed word only from enabled seed and term words, never from entity or suggestion words', function () {
    longestWordRow('STRIKER', LexiconSource::Seed);
    longestWordRow('OFFSIDE', LexiconSource::Term);
    longestWordRow('TRIBUNES', LexiconSource::Seed, enabled: false);
    longestWordRow('NUTMEGGED', LexiconSource::Suggestion);
    foreach (['DELPIERO', 'PLANICKA', 'RONALDO', 'INIESTA', 'ARSENAL', 'BENFICA', 'PARTIZAN', 'VANBASTEN', 'DEBRUYNE', 'SHEVCHENKO'] as $word) {
        longestWordRow($word, LexiconSource::Entity);
    }
    $round = app(LongestWordRound::class);

    $seeds = [];
    foreach (range(1, 100) as $_) {
        $seeds[$round->draw()['seed_word']] = true;
    }

    expect(collect(array_keys($seeds))->sort()->values()->all())->toBe(['OFFSIDE', 'STRIKER']);
});

it('has no board to draw when only entity words have 7 to 10 letters', function () {
    longestWordRow('GOAL', LexiconSource::Seed);
    longestWordRow('DELPIERO', LexiconSource::Entity);

    app(LongestWordRound::class)->draw();
})->throws(NoContentException::class);

it('picks an entity word as the computer word when it is longer than every seed word the letters make', function () {
    longestWordRow('STRIKER', LexiconSource::Seed);
    longestWordRow('DELPIERO', LexiconSource::Entity);

    expect(freshDictionary()->bestWord(mb_str_split(BOARD_WITH_DELPIERO)))->toBe('DELPIERO');
});

it('keeps the pack word as the computer word when an entity word is as long, although its row is older', function (LexiconSource $source) {
    longestWordRow('PIERLOS', LexiconSource::Entity);
    longestWordRow('STRIKER', $source);

    expect(freshDictionary()->bestWord(mb_str_split(BOARD_WITH_DELPIERO)))->toBe('STRIKER');
})->with([LexiconSource::Seed, LexiconSource::Term, LexiconSource::Suggestion]);

it('lists the other enabled words before the entity words, each group by id', function () {
    longestWordRow('PLANICKA', LexiconSource::Entity);
    longestWordRow('STRIKER', LexiconSource::Seed);
    longestWordRow('DELPIERO', LexiconSource::Entity);
    longestWordRow('OFFSIDE', LexiconSource::Term);
    longestWordRow('NUTMEG', LexiconSource::Suggestion);
    longestWordRow('REFEREE', LexiconSource::Seed, enabled: false);

    expect(freshDictionary()->words())->toBe(['STRIKER', 'OFFSIDE', 'NUTMEG', 'PLANICKA', 'DELPIERO'])
        ->and(freshDictionary()->seedWords())->toBe(['STRIKER', 'OFFSIDE']);
});

it('has an entity word while its row is enabled and not once it is disabled', function () {
    $row = longestWordRow('DELPIERO', LexiconSource::Entity);

    expect(freshDictionary()->has('DELPIERO'))->toBeTrue();

    $row->update(['enabled' => false]);

    expect(freshDictionary()->has('DELPIERO'))->toBeFalse()
        ->and(freshDictionary()->words())->not->toContain('DELPIERO');
});

it('looks up one word without loading the lexicon, once per word', function () {
    longestWordRow('DELPIERO', LexiconSource::Entity);
    longestWordRow('STRIKER', LexiconSource::Seed);
    $dictionary = freshDictionary();
    DB::enableQueryLog();

    expect($dictionary->has('DELPIERO'))->toBeTrue()
        ->and($dictionary->has('DELPIERO'))->toBeTrue()
        ->and($dictionary->has('TRIBE'))->toBeFalse()
        ->and($dictionary->has('TRIBE'))->toBeFalse();

    $log = DB::getQueryLog();
    DB::disableQueryLog();
    expect($log)->toHaveCount(2)
        ->and($log[0]['query'])->toContain('`word` = ?')
        ->and($log[0]['bindings'])->toContain('DELPIERO');
});

it('matches a word exactly as written, whether or not the lexicon is loaded', function (string $word) {
    longestWordRow('DELPIERO', LexiconSource::Entity);

    $unloaded = freshDictionary();
    $loaded = freshDictionary();
    $loaded->words();

    expect($unloaded->has($word))->toBeFalse()
        ->and($loaded->has($word))->toBeFalse();
})->with(['lower case' => 'delpiero', 'accented' => 'DÉLPIERO', 'trailing space' => 'DELPIERO ', 'trailing newline' => "DELPIERO\n", 'empty' => '']);

it('scores a locked-in entity word as a football word, 2 points a letter', function () {
    seedContent();
    longestWordRow('DELPIERO', LexiconSource::Entity);
    $id = stoppedDelPieroBoard();
    expect(test()->getJson("/api/games/{$id}")->json('rounds.longest_word.view.computer_word'))->toBeNull();

    $round = play($id, 'longest-word/submit', ['word' => 'delpiero'])->assertOk()->json('rounds.longest_word');

    expect($round['view']['in_dictionary'])->toBeTrue()
        ->and($round['score'])->toBe(16)
        ->and($round['view']['computer_word'])->toBe('DELPIERO');
});

it('keeps a pending suggestion and the score when the counted word becomes an entity word', function () {
    seedContent();
    $id = stoppedDelPieroBoard();
    play($id, 'longest-word/submit', ['word' => 'DELPIERO'])->assertOk();
    expect(play($id, 'longest-word/accept', ['accept' => true])->assertOk()->json('rounds.longest_word.score'))->toBe(16);

    longestWordRow('DELPIERO', LexiconSource::Entity);
    freshDictionary();
    $round = test()->getJson("/api/games/{$id}")->assertOk()->json('rounds.longest_word');

    expect($round['view']['in_dictionary'])->toBeTrue()
        ->and($round['view']['accepted'])->toBeTrue()
        ->and($round['score'])->toBe(16)
        ->and(WordSuggestion::query()->sole()->status)->toBe(SuggestionStatus::Pending);
});

it('draws a board from 50 000 enabled words in under a second', function () {
    seedContent();
    $words = array_fill_keys(LexiconWord::query()->pluck('word')->all(), true);
    $missing = 50_000 - LexiconWord::query()->where('enabled', true)->count();
    // Made-up entity words of 2 to 12 letters, the same ones in every run.
    $random = new Randomizer(new Mt19937(85));
    $rows = [];
    while (count($rows) < $missing) {
        $word = $random->getBytesFromString('ABCDEFGHIJKLMNOPQRSTUVWXYZ', $random->getInt(2, 12));
        if (isset($words[$word])) {
            continue;
        }
        $words[$word] = true;
        $rows[] = [
            'word' => $word, 'display' => $word, 'length' => mb_strlen($word),
            'source' => LexiconSource::Entity->value, 'enabled' => true,
        ];
    }
    foreach (array_chunk($rows, 2000) as $chunk) {
        LexiconWord::query()->insert($chunk);
    }
    expect(LexiconWord::query()->where('enabled', true)->count())->toBe(50_000);
    freshDictionary();
    $round = app(LongestWordRound::class);

    $start = hrtime(true);
    $draw = $round->draw();
    $milliseconds = (hrtime(true) - $start) / 1e6;

    expect($draw['letters'])->toHaveCount(12)
        ->and(mb_strlen($draw['best_word']))->toBeGreaterThanOrEqual(mb_strlen($draw['seed_word']))
        ->and($milliseconds)->toBeLessThan(1000.0);
});
