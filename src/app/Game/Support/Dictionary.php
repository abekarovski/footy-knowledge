<?php

namespace App\Game\Support;

use App\Models\Word;

/**
 * The football word list of Longest Word. Order matters: among equally long words the computer picks the one
 * listed first, like the original.
 */
class Dictionary
{
    /** @var list<string>|null */
    private ?array $words = null;

    /** @var array<string, true>|null */
    private ?array $index = null;

    /**
     * @return list<string>
     */
    public function words(): array
    {
        return $this->words ??= Word::query()->orderBy('id')->pluck('word')->all();
    }

    public function has(string $word): bool
    {
        $this->index ??= array_fill_keys($this->words(), true);

        return isset($this->index[$word]);
    }

    /**
     * Uses only letters on the board, each at most as often as it is there.
     *
     * @param  list<string>  $bag
     */
    public function canMake(string $word, array $bag): bool
    {
        foreach (mb_str_split($word) as $letter) {
            $i = array_search($letter, $bag, true);
            if ($i === false) {
                return false;
            }
            unset($bag[$i]);
        }

        return true;
    }

    /**
     * The longest word the bag can make ('' when none).
     *
     * @param  list<string>  $bag
     */
    public function bestWord(array $bag): string
    {
        $best = '';
        foreach ($this->words() as $word) {
            if (mb_strlen($word) > mb_strlen($best) && $this->canMake($word, $bag)) {
                $best = $word;
            }
        }

        return $best;
    }
}
