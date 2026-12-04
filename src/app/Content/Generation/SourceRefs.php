<?php

namespace App\Content\Generation;

use InvalidArgumentException;

/**
 * The URL a catalogue ref points at, for the sources of a generated question. The refs are the ones the catalogue
 * snapshot writes (database/catalogue/README.md): a file of a GitHub source at its pinned commit, with a line
 * ("#L12"), a JSON pointer ("#/matches/3") or neither (a league table comes from a whole file), and a Wikidata
 * statement id.
 */
final class SourceRefs
{
    private const string GITHUB = '/^([\w.-]+\/[\w.-]+)@([0-9a-f]{40}):([^#\s]+)(#(L[0-9]+|\/\S*))?$/D';

    private const string STATEMENT = '/^(Q[1-9][0-9]*)\$\S+$/D';

    /**
     * A line stays as the URL's fragment; a JSON pointer is left out (GitHub cannot show it).
     *
     * @throws InvalidArgumentException for any other ref
     */
    public static function url(string $ref): string
    {
        if (preg_match(self::STATEMENT, $ref, $match) === 1) {
            return "https://www.wikidata.org/wiki/{$match[1]}";
        }
        if (preg_match(self::GITHUB, $ref, $match) === 1) {
            $line = isset($match[5]) && str_starts_with($match[5], 'L') ? "#{$match[5]}" : '';

            return "https://github.com/{$match[1]}/blob/{$match[2]}/{$match[3]}{$line}";
        }

        throw new InvalidArgumentException("Unknown catalogue ref \"{$ref}\".");
    }
}
