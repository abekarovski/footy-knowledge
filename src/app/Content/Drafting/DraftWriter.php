<?php

namespace App\Content\Drafting;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/** Writes a draft file into config('content.drafts_path'). Never a live pack file. */
class DraftWriter
{
    /**
     * Pack-format JSON of a list of items: 2-space indent, unescaped slashes and unicode, a trailing newline.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function encode(array $items): string
    {
        $json = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // JSON_PRETTY_PRINT indents by 4; the pack files use 2. Strings never hold a raw newline, so every leading
        // run of spaces is indentation.
        $json = (string) preg_replace_callback('/^( +)/m', fn (array $m) => str_repeat(' ', intdiv(mb_strlen($m[1]), 2)), $json);

        return $json."\n";
    }

    /**
     * Writes the items as a pack-format JSON array (2-space indent) and returns the file path. An existing draft of
     * the same name is replaced.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function write(string $name, array $items): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]*\.json$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid draft file name \"{$name}\".");
        }

        $dir = (string) config('content.drafts_path');
        File::ensureDirectoryExists($dir);
        $path = "{$dir}/{$name}";
        File::put($path, self::encode($items));

        return $path;
    }
}
