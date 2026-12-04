<?php

namespace App\Lexicon;

use App\Support\TextNormalizer;

/**
 * The Longest Word forms of the names of the catalogue: TextNormalizer::lexiconWord() (2 to 12 letters A-Z, so
 * spaces, hyphens, apostrophes and accents are gone) of a name of one word, and of a person's family name.
 */
final class NameWords
{
    /** A surname particle: it stays with the family name (Del Piero, van Dijk, De Bruyne). Compared by norm(). */
    private const array PARTICLES = [
        'abu', 'al', 'ben', 'bin', 'da', 'dal', 'das', 'de', 'degli', 'dei', 'del', 'della', 'delle', 'den', 'der', 'des',
        'di', 'do', 'dos', 'du', 'el', 'la', 'las', 'le', 'lo', 'los', 'mac', 'st', 'te', 'ten', 'ter', 'van', 'vom',
        'von', 'zu',
    ];

    /** Trailing tokens that are no family name. Compared by norm(). */
    private const array SUFFIXES = ['jr', 'sr', 'junior', 'filho', 'ii', 'iii', 'iv'];

    /** A token between two surnames ("Ortega y Gasset"), compared as written: the name is cut before it. */
    private const array CONJUNCTIONS = ['i', 'y', 'e'];

    private const string CHINA = 'Q148';

    /** The nations whose two-token names are family name first: China always, Korea with a hyphen in the second. */
    private const array FAMILY_FIRST = [self::CHINA, 'Q884', 'Q423'];

    /**
     * The family name of a person as one word, null when the name gives none of 2 to 12 letters. In order:
     * 1. quoted nicknames are removed and the name is cut at the first "(" or ",";
     * 2. trailing suffixes (Jr, Sr, Junior, Filho, II, III, IV) are dropped while another token is left;
     * 3. two tokens and a nation that writes the family name first (China; Korea with a hyphen in the second token):
     *    the first token;
     * 4. the name is cut before a conjunction (i, y, e) from the second token on;
     * 5. the last token with every particle directly before it, never the first token of the name (DELPIERO,
     *    VANDIJK); when that is no lexicon word (over 12 letters), the last token alone (NISTELROOY).
     *
     * @param  string|null  $nation  the nation's QID
     */
    public static function family(string $name, ?string $nation): ?string
    {
        $name = (string) preg_replace('/"[^"]*"|“[^”]*”/u', ' ', $name);
        $name = (preg_split('/[(,]/u', $name, 2) ?: [''])[0];
        $tokens = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return null;
        }
        while (count($tokens) > 1 && in_array(TextNormalizer::norm($tokens[count($tokens) - 1]), self::SUFFIXES, true)) {
            array_pop($tokens);
        }
        if (count($tokens) === 2 && in_array($nation, self::FAMILY_FIRST, true) && ($nation === self::CHINA || str_contains($tokens[1], '-'))) {
            return TextNormalizer::lexiconWord($tokens[0]);
        }
        for ($i = 1; $i < count($tokens); $i++) {
            if (in_array($tokens[$i], self::CONJUNCTIONS, true)) {
                $tokens = array_slice($tokens, 0, $i);
                break;
            }
        }
        $last = count($tokens) - 1;
        $start = $last;
        while ($start > 1 && in_array(TextNormalizer::norm($tokens[$start - 1]), self::PARTICLES, true)) {
            $start--;
        }
        $word = TextNormalizer::lexiconWord(implode(' ', array_slice($tokens, $start)));

        return $word === null && $start < $last ? TextNormalizer::lexiconWord($tokens[$last]) : $word;
    }

    /**
     * The lexicon words of those names that are one word after normalisation (PELE, INTER, ARSENAL), each once, in
     * the order given. A name of several words is none, even when it would fit ("Inter 1908").
     *
     * @param  iterable<string>  $names
     * @return list<string>
     */
    public static function oneWords(iterable $names): array
    {
        $words = [];
        foreach ($names as $name) {
            if (str_contains(TextNormalizer::norm($name), ' ')) {
                continue;
            }
            $word = TextNormalizer::lexiconWord($name);
            if ($word !== null) {
                $words[$word] = true;
            }
        }

        return array_keys($words);
    }
}
