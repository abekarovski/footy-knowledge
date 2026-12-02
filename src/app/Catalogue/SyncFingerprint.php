<?php

namespace App\Catalogue;

use FilesystemIterator;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * What a catalogue sync depends on, as one SHA-256: the snapshot files it reads (every file of the snapshot
 * directory that CatalogueSnapshot knows, and team-name-links.json), the content pack's entities.json (the pack owns
 * the names of its entities and their kinds, which the sync checks), and the code of the sync itself: every PHP file
 * under app/Catalogue at any depth (CatalogueSync, EntityWriter, Reconciler, Fetch/Competitions, Identity/, Checks/,
 * ...), config/catalogue.php, every class under app/ they use outside app/Catalogue (models, enums, App\Support,
 * App\Content, ...: see dependencies(), followed through the classes found) and every migration. A sync whose
 * fingerprint equals the one its last real run recorded (CatalogueSync::recorded()) has nothing to do and is skipped.
 * A fact in the database that someone changed by hand is not seen: catalogue:sync --force syncs regardless.
 *
 * Every part is hashed as its label, size and bytes, so a file that moves, appears or disappears changes the result.
 */
final class SyncFingerprint
{
    /**
     * The SHA-256 (hex) of the parts(), each as its label, size and bytes.
     */
    public static function of(string $snapshotDir): string
    {
        $hash = hash_init('sha256');
        foreach (self::parts($snapshotDir) as $label => $path) {
            hash_update($hash, $label."\0".(is_file($path) ? (string) filesize($path) : 'absent')."\0");
            if (is_file($path)) {
                hash_update_file($hash, $path);
            }
        }

        return hash_final($hash);
    }

    /**
     * The files the fingerprint covers, by label, in hashing order; a file that does not exist counts as absent.
     *
     * @return array<string, string> label => path
     */
    public static function parts(string $snapshotDir): array
    {
        $snapshotDir = mb_rtrim($snapshotDir, '/');
        $parts = [];
        foreach ([...array_keys(CatalogueSnapshot::FILES), ...CatalogueSnapshot::FACT_FILES] as $file) {
            $parts["snapshot/$file.jsonl"] = "$snapshotDir/$file.jsonl";
        }
        $parts['snapshot/team-name-links.json'] = "$snapshotDir/team-name-links.json";
        $parts['pack/entities.json'] = mb_rtrim((string) config('content.path'), '/').'/entities.json';
        $code = self::phpFiles(__DIR__);
        foreach ($code as $path) {
            $parts['code/'.mb_substr($path, mb_strlen(__DIR__) + 1)] = $path;
        }
        $parts['config/catalogue.php'] = config_path('catalogue.php');
        foreach (self::dependencies($code) as $label => $path) {
            $parts[$label] = $path;
        }
        foreach (glob(database_path('migrations/*.php')) ?: [] as $path) {
            $parts['migrations/'.basename($path)] = $path;
        }

        return $parts;
    }

    /**
     * The files under app/ that $files use outside app/Catalogue, and those they use in turn, by label
     * (`app/Models/X.php`, sorted). A file uses another when it names it: a `use App\...;` line (grouped
     * `use App\Models\{A, B as C};` and aliased forms included), a fully qualified `\App\...` name in code, or a name in code that is a
     * class of its own namespace (no import needed; comments and strings do not count). Files under app/Catalogue are not listed, parts() hashes them as code/.
     *
     * @param  list<string>  $files
     * @param  string|null  $root  the app directory (default app_path())
     * @return array<string, string> label => path
     */
    public static function dependencies(array $files, ?string $root = null): array
    {
        $root = mb_rtrim($root ?? app_path(), '/');
        $catalogue = "$root/Catalogue/";
        $found = [];
        $seen = array_fill_keys($files, true);
        $queue = $files;
        while ($queue !== []) {
            $source = (string) file_get_contents((string) array_shift($queue));
            $names = [];
            if (preg_match_all('/^use\s+App\\\\([^;{]+?)(?:\s+as\s+\w+)?;/m', $source, $matches) > 0) {
                array_push($names, ...$matches[1]);
            }
            if (preg_match_all('/^use\s+App\\\\([^;{]*)\{([^}]*)\}\s*;/m', $source, $groups, PREG_SET_ORDER) > 0) {
                foreach ($groups as [, $prefix, $members]) {
                    foreach (explode(',', $members) as $member) {
                        $names[] = $prefix.preg_replace('/\s+as\s+\w+\s*$/', '', mb_trim($member));
                    }
                }
            }
            $own = preg_match('/^namespace\s+App\\\\?([^;]*);/m', $source, $namespace) === 1 ? mb_trim($namespace[1], '\\') : null;
            foreach (PhpToken::tokenize($source) as $token) {
                if ($token->id === T_NAME_FULLY_QUALIFIED && str_starts_with($token->text, '\\App\\')) {
                    $names[] = mb_substr($token->text, 5);
                } elseif ($own !== null && $token->id === T_STRING) {
                    $names[] = $own === '' ? $token->text : "$own\\{$token->text}";
                }
            }
            foreach ($names as $name) {
                $relative = str_replace('\\', '/', mb_trim($name)).'.php';
                $path = "$root/$relative";
                if (isset($seen[$path]) || ! is_file($path)) {
                    continue;
                }
                $seen[$path] = true;
                $queue[] = $path;
                if (! str_starts_with($path, $catalogue)) {
                    $found["app/$relative"] = $path;
                }
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * Every .php file under $dir at any depth, sorted by path.
     *
     * @return list<string>
     */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
