<?php

namespace App\Content\Generation;

use App\Catalogue\JsonLines;

/**
 * The Wikidata sitelink counts of a catalogue snapshot directory (sitelinks.jsonl), the popularity signal of the
 * generated puzzles. It is no file of CatalogueSnapshot: catalogue:sync neither loads nor fingerprints it.
 */
final class Sitelinks
{
    public const string FILE = 'sitelinks.jsonl';

    /** @param  array<string, int>  $counts  by QID */
    private function __construct(private readonly array $counts) {}

    /** The counts of $directory's sitelinks.jsonl; none when it has no such file. */
    public static function read(string $directory): self
    {
        $counts = [];
        $file = mb_rtrim($directory, '/').'/'.self::FILE;
        if (is_file($file)) {
            foreach (JsonLines::read($file) as $line) {
                $counts[(string) $line['qid']] = (int) $line['sitelinks'];
            }
        }

        return new self($counts);
    }

    /** The count of $qid; 0 without a line for it, and without a QID. */
    public function of(?string $qid): int
    {
        return $qid === null ? 0 : $this->counts[$qid] ?? 0;
    }

    /** @return array<string, int> by QID, in the order of the file */
    public function all(): array
    {
        return $this->counts;
    }

    /**
     * The QIDs with a line of at least $min.
     *
     * @return list<string>
     */
    public function atLeast(int $min): array
    {
        return array_keys(array_filter($this->counts, fn (int $count): bool => $count >= $min));
    }
}
