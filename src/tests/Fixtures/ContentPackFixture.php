<?php

namespace Tests\Fixtures;

use App\Content\ContentPack;
use Illuminate\Support\Facades\File;

/**
 * Copies of the fixture content packs in tests/Fixtures/content/ with changes, so each test can break one
 * thing. The copies live in the system temp directory; cleanup() removes them.
 */
final class ContentPackFixture
{
    public const string DIR = __DIR__.'/content';

    /** @var list<string> */
    private static array $made = [];

    /**
     * A copy of the fixture pack $from. $changes maps a file name without .json to a callback that gets the
     * decoded file and returns its new content, or to null to leave the file out. $extra maps a path inside
     * the pack to raw file content.
     *
     * @param  array<string, (callable(mixed): mixed)|null>  $changes
     * @param  array<string, string>  $extra
     */
    public static function make(array $changes = [], array $extra = [], string $from = 'valid'): string
    {
        $dir = sys_get_temp_dir().'/footy-content-'.bin2hex(random_bytes(6));
        File::copyDirectory(self::DIR.'/'.$from, $dir);
        self::$made[] = $dir;

        foreach ($changes as $name => $change) {
            $file = "$dir/$name.json";
            if ($change === null) {
                File::delete($file);

                continue;
            }
            $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            file_put_contents($file, json_encode($change($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
        foreach ($extra as $path => $content) {
            File::ensureDirectoryExists(dirname("$dir/$path"));
            file_put_contents("$dir/$path", $content);
        }

        return $dir;
    }

    /**
     * A copy of the files of the live pack (database/content), no drafts/. Left out are only the generated files
     * ContentPack reads from content.path (ContentPack::GENERATED, ContentPack::GENERATED_FILES); the generated Step by
     * Step file, which is read from content.generated_path, is copied like any other file. For a test that needs the
     * live pack without those generated items: syncing thousands of them costs seconds per sync.
     */
    public static function liveWithoutGenerated(): string
    {
        $dir = sys_get_temp_dir().'/footy-content-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($dir);
        self::$made[] = $dir;

        $generated = array_map(fn (string $name) => "$name.json", [ContentPack::GENERATED, ...array_keys(ContentPack::GENERATED_FILES)]);
        foreach (File::files(database_path('content')) as $file) {
            if (! in_array($file->getFilename(), $generated, true)) {
                File::copy($file->getPathname(), "$dir/".$file->getFilename());
            }
        }

        return $dir;
    }

    /**
     * Points config content.cache_path at a new empty directory, so a test's fake Wikidata entities never land
     * in the real cache (storage/app/content-cache).
     */
    public static function useScratchCache(): void
    {
        $dir = sys_get_temp_dir().'/footy-content-cache-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($dir);
        self::$made[] = $dir;
        config(['content.cache_path' => $dir]);
    }

    public static function cleanup(): void
    {
        foreach (self::$made as $dir) {
            File::deleteDirectory($dir);
        }
        self::$made = [];
    }
}
