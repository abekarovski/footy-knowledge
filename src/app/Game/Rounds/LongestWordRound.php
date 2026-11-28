<?php

namespace App\Game\Rounds;

use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Game\RoundType;
use App\Game\Support\Dictionary;
use App\Models\GameRound;
use Random\Randomizer;

/**
 * Longest Word: 12 letters (a dictionary word of 7 to 10 letters padded with random ones), revealed one every
 * 250 ms after Stop, then 60 seconds to lock in a word. 2 points a letter.
 *
 * state: phase pick|play|done, stopped_at and play_ends_at (epoch ms), word (null until done, '' for no word),
 * accepted (the player counts a word that is not in the dictionary).
 */
class LongestWordRound extends Round
{
    public function __construct(private readonly Dictionary $dictionary) {}

    public function type(): RoundType
    {
        return RoundType::LongestWord;
    }

    public function start(): array
    {
        return [
            'content' => ['bag' => $this->makeBag()],
            'state' => ['phase' => 'pick', 'stopped_at' => null, 'play_ends_at' => null, 'word' => null, 'accepted' => false],
        ];
    }

    /**
     * @return list<string>
     */
    public function makeBag(): array
    {
        $config = config('game.longest_word');
        $pool = array_values(array_filter(
            $this->dictionary->words(),
            fn (string $w) => mb_strlen($w) >= $config['seed_min_length'] && mb_strlen($w) <= $config['seed_max_length'],
        ));
        if ($pool === []) {
            throw new NoContentException('No dictionary word of 7 to 10 letters: run the database seeder.');
        }

        $random = new Randomizer;
        $bag = mb_str_split($pool[$random->getInt(0, count($pool) - 1)]);
        while (count($bag) < $config['letters']) {
            $set = $random->nextFloat() < $config['vowel_chance'] ? $config['vowels'] : $config['consonants'];
            $bag[] = $set[$random->getInt(0, mb_strlen($set) - 1)];
        }

        return $random->shuffleArray($bag);
    }

    public function stop(GameRound $round): void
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
    public function submit(GameRound $round, ?string $word): void
    {
        if ($round->state['phase'] !== 'play') {
            throw RoundActionException::conflict('The round is over.');
        }
        if ($word === null) {
            $this->update($round, ['phase' => 'done', 'word' => '']);

            return;
        }
        $word = (string) preg_replace('/[^A-Z]/', '', mb_strtoupper($word));
        if ($word === '') {
            throw RoundActionException::invalid('Type a word, or choose No word.');
        }
        if (! $this->dictionary->canMake($word, $this->bag($round))) {
            throw RoundActionException::invalid('That word uses letters that aren’t on the board.');
        }
        $this->update($round, ['phase' => 'done', 'word' => $word]);
    }

    public function accept(GameRound $round, bool $accept): void
    {
        $word = $round->state['word'];
        if ($round->state['phase'] !== 'done' || ! $word || ! $this->dictionary->canMake($word, $this->bag($round))
            || $this->dictionary->has($word)) {
            throw RoundActionException::conflict('Only a locked-in word that is not in the football list can be counted.');
        }
        $this->update($round, ['accepted' => $accept]);
    }

    /** The clock ran out (plus the grace period) without a submit: the round ends with no word. */
    public function tick(GameRound $round): bool
    {
        $grace = config('game.longest_word.grace_seconds') * 1000;
        if ($round->state['phase'] === 'play' && now()->getTimestampMs() > $round->state['play_ends_at'] + $grace) {
            $this->update($round, ['phase' => 'done', 'word' => '']);

            return true;
        }

        return false;
    }

    public function view(GameRound $round): array
    {
        $state = $round->state;
        $word = $state['word'];
        $hasWord = is_string($word) && $word !== '';
        $done = $state['phase'] === 'done';

        return [
            'phase' => $state['phase'],
            'bag' => $state['phase'] === 'pick' ? null : $this->bag($round),
            'stopped_at' => $state['stopped_at'],
            'play_ends_at' => $state['play_ends_at'],
            'word' => $word,
            'accepted' => (bool) $state['accepted'],
            'in_dictionary' => $hasWord ? $this->dictionary->has($word) : null,
            'letters_ok' => $hasWord ? $this->dictionary->canMake($word, $this->bag($round)) : null,
            'computer_word' => $done ? $this->dictionary->bestWord($this->bag($round)) : null,
        ];
    }

    public function score(GameRound $round): int
    {
        $state = $round->state;
        $word = $state['word'];
        if ($state['phase'] !== 'done' || ! is_string($word) || $word === '') {
            return 0;
        }
        $counts = $this->dictionary->has($word) || $state['accepted'];

        return $counts && $this->dictionary->canMake($word, $this->bag($round)) ? $this->points('letter') * mb_strlen($word) : 0;
    }

    public function max(): int
    {
        return config('game.longest_word.letters') * $this->points('letter');
    }

    public function isCompleted(GameRound $round): bool
    {
        return $round->state['phase'] === 'done';
    }

    /**
     * @return list<string>
     */
    private function bag(GameRound $round): array
    {
        return $round->content['bag'];
    }
}
