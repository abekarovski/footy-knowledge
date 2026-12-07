<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Enums\SuggestionStatus;
use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Game\Support\Dictionary;
use App\Models\PlayRound;
use App\Models\Round as RoundRow;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Models\WordSuggestion;
use Random\Randomizer;

/**
 * Longest Word: 12 letters (a seed or term word of the lexicon of 7 to 10 letters padded with random ones; an
 * entity word never seeds a board; the board makes at least 3 seed or term words of 4 or 5 letters), revealed one
 * every 250 ms after Stop, then 60 seconds to lock a word. 2 points a letter.
 *
 * rounds.payload: letters. rounds.secret: seed_word, best_word.
 * state: phase pick|play|done, stopped_at and play_ends_at (epoch ms), word (null until done, '' for no word),
 * accepted (the player counts a word that is not in the lexicon; it becomes a pending word suggestion).
 */
class LongestWordRound extends Round
{
    public function __construct(private readonly Dictionary $dictionary) {}

    public function game(): Game
    {
        return Game::LongestWord;
    }

    public function key(): string
    {
        return 'longest_word';
    }

    /** Longest Word plays on the lexicon, never on puzzles. */
    public function puzzlesNeeded(): int
    {
        return 0;
    }

    /**
     * The letters come from the lexicon: a scope never changes them. With $previous, the seed word is another one than
     * that set's when the lexicon has another.
     */
    public function prepare(?Scope $scope = null, ?RoundSet $previous = null): array
    {
        return [
            'payload' => ['letters' => ($draw = $this->draw($this->previousSeedWord($previous)))['letters']],
            'secret' => ['seed_word' => $draw['seed_word'], 'best_word' => $draw['best_word']],
            'puzzle_ids' => [],
            'state' => ['phase' => 'pick', 'stopped_at' => null, 'play_ends_at' => null, 'word' => null, 'accepted' => false],
        ];
    }

    /**
     * A seed word and 12 letters that make at least `short_words_min` seed or term words of 4 or 5 letters. The seed
     * words are tried in a random order, each with up to `redraws_per_seed` filler draws; when none reaches the
     * minimum the board with the most such words is returned (the first one on a tie).
     *
     * @return array{letters: list<string>, seed_word: string, best_word: string}
     */
    public function draw(?string $avoid = null, ?Randomizer $random = null): array
    {
        $config = config('game.longest_word');
        $random ??= new Randomizer;
        $words = $this->dictionary->seedWords();
        $pool = array_values(array_filter(
            $words,
            fn (string $w) => mb_strlen($w) >= $config['seed_min_length'] && mb_strlen($w) <= $config['seed_max_length'],
        ));
        if ($pool === []) {
            throw new NoContentException('No lexicon word of 7 to 10 letters: run the database seeder.');
        }
        $others = $avoid === null ? $pool : array_values(array_filter($pool, fn (string $w) => $w !== $avoid));
        $pool = $others === [] ? $pool : $others;
        $short = $this->shortWords($words);

        $best = null;
        $bestCount = -1;
        $bestSeed = '';
        foreach ($random->shuffleArray($pool) as $seed) {
            for ($attempt = 0; $attempt < $config['redraws_per_seed']; $attempt++) {
                $letters = mb_str_split($seed);
                while (count($letters) < $config['letters']) {
                    $set = $random->nextFloat() < $config['vowel_chance'] ? $config['vowels'] : $config['consonants'];
                    $letters[] = $set[$random->getInt(0, mb_strlen($set) - 1)];
                }
                $count = $this->countMakeable($short, $letters);
                if ($count > $bestCount) {
                    [$best, $bestCount, $bestSeed] = [$letters, $count, $seed];
                }
                if ($count >= $config['short_words_min']) {
                    break 2;
                }
            }
        }

        $letters = $random->shuffleArray($best ?? []);

        return ['letters' => $letters, 'seed_word' => $bestSeed, 'best_word' => $this->dictionary->bestWord($letters)];
    }

    /**
     * How many enabled seed and term words of `short_min_length` to `short_max_length` letters the board makes.
     *
     * @param  list<string>  $letters
     */
    public function shortWordCount(array $letters): int
    {
        return $this->countMakeable($this->shortWords($this->dictionary->seedWords()), $letters);
    }

    public function stop(PlayRound $round): void
    {
        if ($round->state['phase'] !== 'pick') {
            throw RoundActionException::conflict('The letters are already stopped.');
        }
        $config = config('game.longest_word');
        $now = now()->getTimestampMs();
        $this->update($round, [
            'phase' => 'play',
            'stopped_at' => $now,
            'play_ends_at' => $now + $config['letters'] * $config['reveal_ms'] + $config['seconds'] * 1000,
        ]);
    }

    /**
     * null is "No word". A word with letters that are not on the board is refused and the clock keeps running.
     */
    public function submit(PlayRound $round, ?string $input): void
    {
        if ($round->state['phase'] !== 'play') {
            throw RoundActionException::conflict('The round is over.');
        }
        if ($input === null) {
            $this->update($round, ['phase' => 'done', 'word' => '']);

            return;
        }
        $word = (string) preg_replace('/[^A-Z]/', '', mb_strtoupper($input));
        if ($word === '') {
            throw RoundActionException::invalid('Type a word, or choose No word.');
        }
        if (! $this->dictionary->canMake($word, $this->letters($round))) {
            throw RoundActionException::invalid('That word uses letters that aren’t on the board.');
        }
        $this->update($round, ['phase' => 'done', 'word' => $word]);

        $points = $this->score($round);
        $this->record($round, 'word', $input, $word, $this->dictionary->has($word), $points);
    }

    public function accept(PlayRound $round, bool $accept): void
    {
        $word = $round->state['word'];
        if (! $this->countable($round)) {
            throw RoundActionException::conflict('Only a locked word that is not in the football list can be counted.');
        }
        $this->update($round, ['accepted' => $accept]);

        $suggestion = ['user_id' => $round->play->user_id, 'round_id' => $round->round_id, 'word' => $word];
        if ($accept) {
            WordSuggestion::query()->firstOrCreate($suggestion, ['status' => SuggestionStatus::Pending]);
        } else {
            WordSuggestion::query()->where($suggestion)->where('status', SuggestionStatus::Pending)->delete();
        }
    }

    /** Longest Word's clock starts at Stop, never with the first move or a start. */
    public function begin(PlayRound $round): bool
    {
        return false;
    }

    /** The clock ran out (plus the grace period) without a submit: the round ends with no word. */
    public function tick(PlayRound $round): bool
    {
        $grace = config('game.longest_word.grace_seconds') * 1000;
        if ($round->state['phase'] === 'play' && now()->getTimestampMs() > $round->state['play_ends_at'] + $grace) {
            $this->update($round, ['phase' => 'done', 'word' => '']);

            return true;
        }

        return false;
    }

    public function view(PlayRound $round): array
    {
        $state = $round->state;
        $word = $state['word'];
        $hasWord = is_string($word) && $word !== '';
        $done = $state['phase'] === 'done';

        return [
            'phase' => $state['phase'],
            'bag' => $state['phase'] === 'pick' ? null : $this->letters($round),
            'stopped_at' => $state['stopped_at'],
            'play_ends_at' => $state['play_ends_at'],
            'word' => $word,
            'accepted' => (bool) $state['accepted'],
            'in_dictionary' => $hasWord ? $this->dictionary->has($word) : null,
            'letters_ok' => $hasWord ? $this->dictionary->canMake($word, $this->letters($round)) : null,
            'computer_word' => $done ? (string) $round->round->secret['best_word'] : null,
        ];
    }

    /**
     * The words the player can see on the board, the ones a report may name: the locked-in word, and the
     * computer's word once the round is done. Read from view(), so a word before its reveal is never one of them.
     *
     * @return list<string>
     */
    public function wordsOnScreen(PlayRound $round): array
    {
        $view = $this->view($round);

        return array_values(array_filter(
            [$view['word'], $view['computer_word']],
            fn (mixed $word) => is_string($word) && $word !== '',
        ));
    }

    public function score(PlayRound $round): int
    {
        $state = $round->state;
        $word = $state['word'];
        if ($state['phase'] !== 'done' || ! is_string($word) || $word === '') {
            return 0;
        }
        $counts = $this->dictionary->has($word) || $state['accepted'];

        return $counts && $this->dictionary->canMake($word, $this->letters($round)) ? $this->points('letter') * mb_strlen($word) : 0;
    }

    public function max(): int
    {
        return config('game.longest_word.letters') * $this->points('letter');
    }

    public function isCompleted(PlayRound $round): bool
    {
        return $round->state['phase'] === 'done';
    }

    /** A word outside the list can still be counted (or uncounted) after lock-in, so the play stays open. */
    public function isSettled(PlayRound $round): bool
    {
        return $this->isCompleted($round) && ! $this->countable($round);
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private function shortWords(array $words): array
    {
        $min = config('game.longest_word.short_min_length');
        $max = config('game.longest_word.short_max_length');

        return array_values(array_filter($words, fn (string $w) => mb_strlen($w) >= $min && mb_strlen($w) <= $max));
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $letters
     */
    private function countMakeable(array $words, array $letters): int
    {
        return count(array_filter($words, fn (string $w) => $this->dictionary->canMake($w, $letters)));
    }

    /** The seed word the Longest Word round of $previous used. */
    private function previousSeedWord(?RoundSet $previous): ?string
    {
        if ($previous === null) {
            return null;
        }
        $seed = RoundRow::query()->where('round_set_id', $previous->id)->where('game', $this->game())->first()?->secret['seed_word'] ?? null;

        return is_string($seed) ? $seed : null;
    }

    /** The locked-in word is on the board but not in the football list: the player may count it. */
    private function countable(PlayRound $round): bool
    {
        $word = $round->state['word'];

        return $round->state['phase'] === 'done' && is_string($word) && $word !== ''
            && $this->dictionary->canMake($word, $this->letters($round)) && ! $this->dictionary->has($word);
    }

    /**
     * @return list<string>
     */
    private function letters(PlayRound $round): array
    {
        return $round->round->payload['letters'];
    }
}
