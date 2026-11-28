<?php

namespace App\Game\Support;

use App\Models\LexiconWord;

/**
 * The enabled lexicon words of Longest Word. Order matters: among equally long words the computer picks the one
 * listed first (lowest id), like the original.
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
        return $this->words ??= LexiconWord::query()->where('enabled', true)->orderBy('id')->pluck('word')->all();
    }

    public function has(string $word): bool
    {
        $this->index ??= array_fill_keys($this->words(), true);

        return isset($this->index[$word]);
    }

    /**
     * Uses only letters on the board, each at most as often as it is there.
     *
     * @param  list<string>  $letters
     */
    public function canMake(string $word, array $letters): bool
    {
        foreach (mb_str_split($word) as $letter) {
            $i = array_search($letter, $letters, true);
            if ($i === false) {
                return false;
            }
            unset($letters[$i]);
        }

        return true;
    }

    /**
     * The longest word the letters can make ('' when none).
     *
     * @param  list<string>  $letters
     */
    public function bestWord(array $letters): string
    {
        $best = '';
        foreach ($this->words() as $word) {
            if (mb_strlen($word) > mb_strlen($best) && $this->canMake($word, $letters)) {
                $best = $word;
            }
        }

        return $best;
    }
}
