<?php

namespace App\Catalogue\Fetch;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Writes the catalogue snapshot (format: database/catalogue/README.md): nations.jsonl, stadiums.jsonl, clubs.jsonl
 * and people.jsonl, one JSON object per line with every key of KEYS in that order, lines sorted by the QID's number,
 * a person's spells and a club's stadiums in a fixed order, each line ending in "\n". The same rows always give the
 * same bytes. All four files are written under temporary names first and renamed only when all four are written, so
 * a failed write leaves the previous snapshot as it was.
 */
final class SnapshotWriter
{
    public const array KEYS = [
        'nations' => ['qid', 'name', 'fifa_code'],
        'stadiums' => ['qid', 'name', 'nation', 'city', 'capacity', 'opened_year'],
        'clubs' => ['qid', 'name', 'nation', 'city', 'founded_year', 'stadiums'],
        'people' => ['qid', 'name', 'born', 'nation', 'position', 'spells'],
    ];

    public const array SPELL_KEYS = ['club', 'start', 'end', 'loan'];

    public const array HOME_KEYS = ['stadium', 'from_year', 'to_year'];

    private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * The file content for one kind: every row reduced to its keys in order, sorted.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function encode(string $name, array $rows): string
    {
        $keys = self::KEYS[$name] ?? throw new RuntimeException("Unknown snapshot file \"{$name}\"");
        $lines = [];
        foreach ($rows as $row) {
            $line = self::only($row, $keys);
            if ($name === 'people') {
                $line['spells'] = self::spells((array) $line['spells']);
            } elseif ($name === 'clubs') {
                $line['stadiums'] = self::homes((array) $line['stadiums']);
            }
            $lines[self::number((string) $line['qid'])] = json_encode($line, self::FLAGS)."\n";
        }
        ksort($lines);

        return implode('', $lines);
    }

    /** The number of a QID: Q2 before Q10. */
    public static function number(?string $qid): int
    {
        return $qid === null ? PHP_INT_MAX : (int) mb_substr($qid, 1);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $snapshot  rows per file name of KEYS
     */
    public function write(string $dir, array $snapshot): void
    {
        $contents = [];
        foreach (self::KEYS as $name => $keys) {
            $contents[$name] = self::encode($name, $snapshot[$name] ?? []);
        }

        File::ensureDirectoryExists($dir);
        $suffix = '.tmp-'.bin2hex(random_bytes(4));
        $temporary = [];
        try {
            foreach ($contents as $name => $content) {
                $temporary[$name] = "{$dir}/{$name}.jsonl{$suffix}";
                if (file_put_contents($temporary[$name], $content) === false) {
                    throw new RuntimeException("Could not write {$temporary[$name]}");
                }
            }
            foreach ($temporary as $name => $path) {
                if (! rename($path, "{$dir}/{$name}.jsonl")) {
                    throw new RuntimeException("Could not rename {$path} to {$dir}/{$name}.jsonl");
                }
                unset($temporary[$name]);
            }
        } finally {
            foreach ($temporary as $path) {
                File::delete($path);
            }
        }
    }

    /**
     * Spells by start year (nulls last), start, end (nulls last), club QID number, loan.
     *
     * @param  array<int|string, mixed>  $spells
     * @return list<array<string, mixed>>
     */
    private static function spells(array $spells): array
    {
        $spells = array_map(fn ($spell) => self::only((array) $spell, self::SPELL_KEYS), array_values($spells));
        usort($spells, fn (array $a, array $b) => self::nullsLast(self::year($a['start']), self::year($b['start']))
            ?: self::nullsLast($a['start'], $b['start'])
            ?: self::nullsLast($a['end'], $b['end'])
            ?: self::number($a['club']) <=> self::number($b['club'])
            ?: (bool) $a['loan'] <=> (bool) $b['loan']);

        return $spells;
    }

    /**
     * Home venues by from_year (nulls last), to_year (nulls last), stadium QID number.
     *
     * @param  array<int|string, mixed>  $homes
     * @return list<array<string, mixed>>
     */
    private static function homes(array $homes): array
    {
        $homes = array_map(fn ($home) => self::only((array) $home, self::HOME_KEYS), array_values($homes));
        usort($homes, fn (array $a, array $b) => self::nullsLast($a['from_year'], $b['from_year'])
            ?: self::nullsLast($a['to_year'], $b['to_year'])
            ?: self::number($a['stadium']) <=> self::number($b['stadium']));

        return $homes;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function only(array $row, array $keys): array
    {
        $line = [];
        foreach ($keys as $key) {
            $line[$key] = $row[$key] ?? null;
        }

        return $line;
    }

    private static function year(mixed $date): ?int
    {
        return is_string($date) && preg_match('/^(-?\d+)/', $date, $m) === 1 ? (int) $m[1] : null;
    }

    /** Compares two ints or two strings (strcmp), a null after any value. */
    private static function nullsLast(mixed $a, mixed $b): int
    {
        return match (true) {
            $a === null && $b === null => 0,
            $a === null => 1,
            $b === null => -1,
            is_string($a) && is_string($b) => strcmp($a, $b) <=> 0,
            default => $a <=> $b,
        };
    }
}
