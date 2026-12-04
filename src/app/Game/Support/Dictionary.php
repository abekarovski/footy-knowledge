<?php

namespace App\Game\Support;

use App\Enums\LexiconSource;
use App\Models\LexiconWord;

/**
 * The enabled lexicon words of Longest Word. Order matters: among equally long words the computer picks the one
 * listed first, like the original: the entity words (derived from the catalogue) come after all others, so the
 * pack keeps winning ties, and within each group the lowest id comes first.
 */
class Dictionary
{
    /** @var list<string>|null */
    private ?array $words = null;

    /** @var array<string, true>|null */
    private ?array $index = null;

    /** @var array<string, bool> */
    private array $lookups = [];

    /**
     * @return list<string>
     */
    public function words(): array
    {
        return $this->words ??= LexiconWord::query()->where('enabled', true)
            ->orderByRaw('source = ?', [LexiconSource::Entity->value])->orderBy('id')->pluck('word')->all();
    }

    /**
     * The words a board may be drawn from: the seed and term words, never an entity word.
     *
     * @return list<string>
     */
    public function seedWords(): array
    {
        return LexiconWord::query()->where('enabled', true)
            ->whereIn('source', [LexiconSource::Seed, LexiconSource::Term])
            ->orderBy('id')->pluck('word')->all();
    }

    /**
     * Whether the word, exactly as written (A-Z), is an enabled one. Without the list loaded it asks for this one
     * word: reading the whole lexicon is only worth it for bestWord().
     */
    public function has(string $word): bool
    {
        if ($this->words !== null) {
            $this->index ??= array_fill_keys($this->words, true);

            return isset($this->index[$word]);
        }

        // The pattern first: the column's collation ignores case and accents.
        return $this->lookups[$word] ??= preg_match('/\A[A-Z]{2,12}\z/', $word) === 1
            && LexiconWord::query()->where('enabled', true)->where('word', $word)->exists();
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
