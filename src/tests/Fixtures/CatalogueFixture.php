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
     * make() for changed lines that carry a `sitelinks` key, which no snapshot line holds: the key is taken off the
     * line and its count goes into the copy's sitelinks.jsonl, which then holds exactly these counts. A null count
     * writes no row.
     *
     * @param  array<string, (callable(list<array<string, mixed>>): list<mixed>)|null>  $changes
     */
    public static function counted(array $changes, string $from = 'valid'): string
    {
        $counts = [];
        foreach ($changes as $name => $change) {
            if ($change === null) {
                continue;
            }
            $changes[$name] = function (array $lines) use ($change, &$counts): array {
                return array_map(function (mixed $line) use (&$counts): mixed {
                    if (is_array($line) && array_key_exists('sitelinks', $line)) {
                        if ($line['sitelinks'] !== null) {
                            $counts[$line['qid']] = $line['sitelinks'];
                        }
                        unset($line['sitelinks']);
                    }

                    return $line;
                }, $change($lines));
            };
        }
        $dir = self::make($changes, from: $from);

        uksort($counts, fn (string $a, string $b): int => (int) mb_substr($a, 1) <=> (int) mb_substr($b, 1));
        file_put_contents("$dir/sitelinks.jsonl", implode('', array_map(
            fn (string $qid, int $count): string => json_encode(['qid' => $qid, 'sitelinks' => $count], JSON_THROW_ON_ERROR)."\n",
            array_keys($counts),
            $counts,
        )));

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
