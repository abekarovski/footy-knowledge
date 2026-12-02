<?php

namespace App\Catalogue;

use Generator;
use RuntimeException;

/**
 * Reads JSON Lines files (the catalogue snapshot, database/catalogue) one line at a time, so a file of 87 MB is never
 * in memory as a whole. Nothing here validates a line: CatalogueSnapshot::load() does that once, these readers are
 * for files it has accepted (or, for lines(), report the problem lines themselves).
 */
final class JsonLines
{
    /** The longest line stream_get_line() returns whole (0 would cut it at 8192 bytes). */
    private const int MAX_LINE = 1 << 30;

    /**
     * The raw lines of a file without their newline, keyed by line number from 1. The generator's return value says
     * whether the last line ends in a newline (an empty file counts as complete).
     *
     * @return Generator<int, string, mixed, bool>
     */
    public static function lines(string $path): Generator
    {
        $handle = self::open($path);
        $number = 0;
        try {
            while (($text = stream_get_line($handle, self::MAX_LINE, "\n")) !== false) {
                yield ++$number => $text;
            }
        } finally {
            fclose($handle);
        }

        return self::endsInNewline($path);
    }

    /**
     * The decoded lines of a file, keyed by line number from 1; an empty line is skipped.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public static function read(string $path): Generator
    {
        foreach (self::lines($path) as $number => $text) {
            if ($text !== '') {
                yield $number => self::decode($text);
            }
        }
    }

    /**
     * The decoded lines of a file keyed by the byte offset each starts at, to read one again with at().
     *
     * @return Generator<int, array<string, mixed>>
     */
    public static function scan(string $path): Generator
    {
        $handle = self::open($path);
        try {
            while (($offset = ftell($handle)) !== false && ($text = stream_get_line($handle, self::MAX_LINE, "\n")) !== false) {
                if ($text !== '') {
                    yield $offset => self::decode($text);
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The lines that start at the byte offsets scan() gave, in the order given (ascending is the fast order).
     *
     * @param  list<int>  $offsets
     * @return Generator<int, array<string, mixed>>
     */
    public static function at(string $path, array $offsets): Generator
    {
        $handle = self::open($path);
        try {
            foreach ($offsets as $offset) {
                fseek($handle, $offset);
                $text = stream_get_line($handle, self::MAX_LINE, "\n");
                if ($text === false) {
                    throw new RuntimeException("$path: no line at byte $offset.");
                }
                yield self::decode($text);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Lists of $size items from any iterable, the last one shorter; none for an empty one.
     *
     * @template T
     *
     * @param  iterable<T>  $items
     * @return Generator<int, list<T>>
     */
    public static function chunks(iterable $items, int $size): Generator
    {
        $chunk = [];
        foreach ($items as $item) {
            $chunk[] = $item;
            if (count($chunk) === $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $text): array
    {
        $line = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($line)) {
            throw new RuntimeException('A line of a JSON Lines file is not an object.');
        }

        return $line;
    }

    private static function endsInNewline(string $path): bool
    {
        if (filesize($path) === 0) {
            return true;
        }
        $handle = self::open($path);
        fseek($handle, -1, SEEK_END);
        $last = fread($handle, 1);
        fclose($handle);

        return $last === "\n";
    }

    /**
     * @return resource
     */
    private static function open(string $path)
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("$path: cannot be read.");
        }

        return $handle;
    }
}
