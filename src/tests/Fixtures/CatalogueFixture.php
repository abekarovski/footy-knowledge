<?php

namespace Tests\Fixtures;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Copies of the fixture catalogue snapshots in tests/Fixtures/catalogue/snapshot/ with changes, so each test can
 * change or break one thing. The copies live in the system temp directory; cleanup() removes them.
 */
final class CatalogueFixture
{
    public const string DIR = __DIR__.'/catalogue/snapshot';

    /** @var list<string> */
    private static array $made = [];

    /**
     * A copy of the fixture snapshot $from. $changes maps a file name without .jsonl to a callback that gets the
     * decoded lines and returns the new ones (written one JSON object per line, as the snapshot format says), or
     * to null to leave the file out. $extra maps a path inside the snapshot to raw file content.
     *
     * @param  array<string, (callable(list<array<string, mixed>>): list<mixed>)|null>  $changes
     * @param  array<string, string>  $extra
     */
    public static function make(array $changes = [], array $extra = [], string $from = 'valid'): string
    {
        $dir = sys_get_temp_dir().'/footy-catalogue-'.bin2hex(random_bytes(6));
        File::copyDirectory(self::DIR.'/'.$from, $dir);
        self::$made[] = $dir;

        foreach ($changes as $name => $change) {
            $file = "$dir/$name.jsonl";
            if ($change === null) {
                File::delete($file);

                continue;
            }
            $lines = array_map(
                fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter(explode("\n", (string) file_get_contents($file)), fn (string $line) => $line !== '')),
            );
            file_put_contents($file, implode('', array_map(
                fn (mixed $line) => json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n",
                $change($lines),
            )));
        }
        foreach ($extra as $path => $content) {
            File::ensureDirectoryExists(dirname("$dir/$path"));
            file_put_contents("$dir/$path", $content);
        }

        return $dir;
    }

    /**
     * The decoded lines of one file of the fixture snapshot $from.
     *
     * @return list<array<string, mixed>>
     */
    public static function lines(string $name, string $from = 'valid'): array
    {
        $content = (string) file_get_contents(self::DIR."/$from/$name.jsonl");

        return array_map(
            fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", $content), fn (string $line) => $line !== '')),
        );
    }

    /**
     * The row counts a sync of the pack in $packDir followed by a sync of the fixture snapshot $from leaves, counted from
     * the two inputs and not from the database: one entity per QID of the pack's entities.json and of the snapshot's seven
     * entity files, one name alias per entity plus every alias of entities.json, and per child table the pack entities of
     * its kind together with the lines of its snapshot file.
     *
     * @return array{entities: int, entity_aliases: int, people: int, clubs: int, nations: int, stadiums: int}
     */
    public static function countsWithPack(string $packDir, string $from = 'valid'): array
    {
        /** @var list<array{qid: string, kind: string, aliases?: list<string>}> $pack */
        $pack = json_decode((string) file_get_contents("$packDir/entities.json"), true, flags: JSON_THROW_ON_ERROR);

        $all = array_column($pack, 'qid');
        $counts = [];
        $kinds = [
            'people' => 'person', 'clubs' => 'club', 'nations' => 'nation', 'stadiums' => 'stadium',
            'national_teams' => null, 'competitions' => null, 'editions' => null,
        ];
        foreach ($kinds as $file => $kind) {
            $qids = array_column(self::lines($file, $from), 'qid');
            array_push($all, ...$qids);
            if ($kind !== null) {
                $packQids = array_column(array_filter($pack, fn (array $entity) => $entity['kind'] === $kind), 'qid');
                $counts[$file] = count(array_unique([...$packQids, ...$qids]));
            }
        }
        $entities = count(array_unique($all));
        $aliases = array_sum(array_map(fn (array $entity) => count($entity['aliases'] ?? []), $pack));

        return [
            'entities' => $entities,
            'entity_aliases' => $entities + $aliases,
            'people' => $counts['people'],
            'clubs' => $counts['clubs'],
            'nations' => $counts['nations'],
            'stadiums' => $counts['stadiums'],
        ];
    }

    /**
     * Runs $callback and counts the queries that look up stored entity kinds by QID: the query of
     * CatalogueSnapshot::checkDatabase() (once per non-empty snapshot file) and of ContentPack::checkDatabase()
     * (once), so one CatalogueSnapshot::checkDatabase() sends a fixed number of them.
     */
    public static function kindLookups(Closure $callback): int
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count) {
            if (str_starts_with($query->sql, 'select `wikidata_qid`, `kind` from `entities` where `wikidata_qid` in')) {
                $count++;
            }
        });
        $callback();

        return $count;
    }

    public static function cleanup(): void
    {
        foreach (self::$made as $dir) {
            File::deleteDirectory($dir);
        }
        self::$made = [];
    }
}
