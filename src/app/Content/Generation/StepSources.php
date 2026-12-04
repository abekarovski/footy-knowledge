<?php

namespace App\Content\Generation;

use App\Enums\FactSource;
use Carbon\CarbonInterface;

/** The `{url, note}` sources of a generated clue, built from the catalogue's source references. */
final class StepSources
{
    /** A Wikidata statement id: `q<n>$<guid>`. */
    private const string STATEMENT_REF = '/^(?<item>q[1-9][0-9]*)\$./iD';

    /** A reference into a GitHub file at a commit: `<repo>@<sha>:<path>`, then `#L<line>` or `#/<json pointer>`. */
    private const string FILE_REF = '/^(?<repo>[^@]+)@(?<sha>[0-9a-f]+):(?<path>[^#]+)(?<frag>#.*)?$/D';

    /**
     * The source of a fact row, or null when no page can be built from its reference.
     *
     * @param  string  $what  what the row says, for the note
     * @param  int  $rows  the number of rows a counted clue stands on; the source cites one of them
     * @return array{url: string, note: string}|null
     */
    public static function forRow(FactSource $source, ?string $ref, string $what, ?CarbonInterface $retrievedAt, int $rows = 1): ?array
    {
        if ($ref === null) {
            return null;
        }

        $url = $source === FactSource::Wikidata ? self::statementUrl($ref) : self::fileUrl($ref);

        if ($url === null) {
            return null;
        }

        $label = match ($source) {
            FactSource::Wikidata => 'Wikidata',
            FactSource::Openfootball => 'openfootball',
            FactSource::Martj42 => 'martj42/international_results',
        };
        $note = "$label $what: $ref";

        if ($retrievedAt !== null) {
            $note .= ', retrieved '.$retrievedAt->format('Y-m-d');
        }

        if ($rows > 1) {
            $note .= " (1 of $rows rows)";
        }

        return ['url' => $url, 'note' => $note];
    }

    /**
     * The source of a fact stored as a plain column, which carries no reference: the Wikidata page of its subject.
     *
     * @param  string  $what  the Wikidata property the column is read from, for the note
     * @return array{url: string, note: string}
     */
    public static function forColumn(string $qid, string $what): array
    {
        return ['url' => self::itemUrl($qid), 'note' => "Wikidata $what: $qid"];
    }

    private static function statementUrl(string $ref): ?string
    {
        return preg_match(self::STATEMENT_REF, $ref, $match) === 1 ? self::itemUrl(mb_strtoupper($match['item'])) : null;
    }

    /** A line fragment goes into the URL; a JSON pointer has no anchor on GitHub. */
    private static function fileUrl(string $ref): ?string
    {
        if (preg_match(self::FILE_REF, $ref, $match) !== 1) {
            return null;
        }

        $fragment = $match['frag'] ?? '';
        $line = preg_match('/^#L[0-9]+$/D', $fragment) === 1 ? $fragment : '';

        return "https://github.com/{$match['repo']}/blob/{$match['sha']}/{$match['path']}{$line}";
    }

    private static function itemUrl(string $qid): string
    {
        return "https://www.wikidata.org/wiki/$qid";
    }
}
