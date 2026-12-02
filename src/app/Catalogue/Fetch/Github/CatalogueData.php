<?php

namespace App\Catalogue\Fetch\Github;

use RuntimeException;

/**
 * The committed Wikidata snapshot a GitHub fetch resolves against, read from the catalogue directory (`--path`), plus
 * the national team player candidates of the newest Wikidata run (`<runs>/<Ymd-His>/wikidata/candidates.jsonl`): the
 * people.jsonl keys plus `names`. A file that is not there reads as no rows. Plain data: nothing here resolves or writes.
 */
final class CatalogueData
{
    /**
     * @param  list<array<string, mixed>>  $people  people.jsonl
     * @param  list<array<string, mixed>>  $names  names.jsonl
     * @param  list<array<string, mixed>>  $nationalTeams  national_teams.jsonl
     * @param  list<array<string, mixed>>  $nations  nations.jsonl
     * @param  list<array<string, mixed>>  $clubs  clubs.jsonl
     * @param  list<array<string, mixed>>  $editions  editions.jsonl
     * @param  list<array<string, mixed>>  $teamNames  team_names.jsonl (Wikidata's)
     * @param  list<array<string, mixed>>  $overrides  identity-overrides.jsonl
     * @param  list<array<string, mixed>>  $review  review.jsonl, every source
     * @param  array<string, array<string, mixed>>  $candidates  qid => candidate row (with `names`)
     */
    public function __construct(
        public readonly string $dir,
        public readonly array $people,
        public readonly array $names,
        public readonly array $nationalTeams,
        public readonly array $nations,
        public readonly array $clubs,
        public readonly array $editions,
        public readonly array $teamNames,
        public readonly array $overrides,
        public readonly array $review,
        public readonly array $candidates,
        public readonly ?string $candidatesPath,
    ) {}

    /**
     * @param  string  $runsPath  config('catalogue.runs_path'): where the newest wikidata/candidates.jsonl is looked for
     */
    public static function load(string $dir, string $runsPath): self
    {
        $candidatesPath = self::newestCandidates($runsPath);
        $candidates = [];
        foreach ($candidatesPath === null ? [] : self::readFile($candidatesPath) as $row) {
            $candidates[(string) $row['qid']] = $row;
        }

        return new self(
            $dir,
            self::read($dir, 'people'),
            self::read($dir, 'names'),
            self::read($dir, 'national_teams'),
            self::read($dir, 'nations'),
            self::read($dir, 'clubs'),
            self::read($dir, 'editions'),
            self::read($dir, 'team_names'),
            self::read($dir, 'identity-overrides'),
            self::read($dir, 'review'),
            $candidates,
            $candidatesPath,
        );
    }

    /**
     * The rows of a snapshot file ("people", "openfootball/matches"); none when the file is missing.
     *
     * @return list<array<string, mixed>>
     */
    public static function read(string $dir, string $file): array
    {
        $path = mb_rtrim($dir, '/')."/{$file}.jsonl";

        return is_file($path) ? self::readFile($path) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function readFile(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException("Could not read {$path}");
        }

        $rows = [];
        $number = 0;
        while (($line = fgets($handle)) !== false) {
            $number++;
            $line = mb_rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row) || array_is_list($row)) {
                fclose($handle);

                throw new RuntimeException("{$path}:{$number} is not a JSON object.");
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /** The newest run's candidates.jsonl (run directories sort by their Ymd-His name), null when there is none. */
    private static function newestCandidates(string $runsPath): ?string
    {
        $found = glob(mb_rtrim($runsPath, '/').'/*/wikidata/candidates.jsonl') ?: [];
        if ($found === []) {
            return null;
        }
        rsort($found);

        return $found[0];
    }
}
