<?php

namespace App\Content\Drafting;

use App\Support\TextNormalizer;

/**
 * Matches national team names across the datasets and Wikidata. Only the team identity is mapped; dates, scores and
 * winners still have to agree.
 */
final class TeamNames
{
    /**
     * Names that differ between the datasets at the pinned commits, mapped to the martj42 name. martj42 files former
     * teams under their successor (its former_names.csv: Soviet Union, Dutch East Indies, Zaire, Serbia and
     * Montenegro) and calls West Germany "Germany" and East Germany "German DR" in results.csv; openfootball
     * worldcup.json writes "USA" where the others write "United States".
     *
     * @var array<string, string>
     */
    private const array SAME_TEAM = [
        'West Germany' => 'Germany',
        'East Germany' => 'German DR',
        'Soviet Union' => 'Russia',
        'Dutch East Indies' => 'Indonesia',
        'Zaire' => 'DR Congo',
        'Serbia and Montenegro' => 'Serbia',
        'USA' => 'United States',
    ];

    /** The comparison key of a dataset team name. */
    public static function key(string $name): string
    {
        $name = mb_trim($name);

        return TextNormalizer::norm(self::SAME_TEAM[$name] ?? $name);
    }

    /**
     * The country part of a Wikidata national team label ("Italy men's national association football team",
     * "Argentina national football team" give "Italy", "Argentina").
     */
    public static function fromWikidataLabel(string $label): string
    {
        return mb_trim((string) preg_replace("/\\s+(men['’]s\\s+)?national\\s+(association\\s+)?football\\s+team$/iu", '', $label));
    }

    public static function same(string $a, string $b): bool
    {
        return self::key($a) === self::key($b);
    }
}
