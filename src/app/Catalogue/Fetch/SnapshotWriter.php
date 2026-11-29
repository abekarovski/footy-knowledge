<?php

namespace App\Catalogue\Fetch;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Writes the catalogue snapshot (format: database/catalogue/README.md): nations.jsonl, stadiums.jsonl, clubs.jsonl
 * and people.jsonl, one JSON object per line with every key of KEYS in that order, lines sorted by the QID's number,
 * a person's spells and a club's stadiums in a fixed order, each line ending in "\n". The same rows always give the
 * same bytes. All four files are written under temporary names first; only when all four are written are the
 * previous files moved aside to backup names and the new ones renamed into place. When a write or a rename fails, the
 * new files are removed and the backups renamed back, so the previous snapshot stays as it was; the backups are
 * deleted only after all four new files are in place.
 */
final class SnapshotWriter
{
    public const array KEYS = [
        'nations' => ['qid', 'name', 'fifa_code', 'confederation'],
        'stadiums' => ['qid', 'name', 'nation', 'city', 'capacity', 'opened_year'],
        'clubs' => ['qid', 'name', 'nation', 'city', 'founded_year', 'stadiums'],
        'people' => ['qid', 'name', 'born', 'nation', 'position', 'spells'],
    ];

    public const array SPELL_KEYS = ['club', 'start', 'end', 'loan'];

    public const array HOME_KEYS = ['stadium', 'from_year', 'to_year'];

    private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param  string|null  $suffix  the suffix of the temporary and backup names (".tmp-<8 random hex digits>" when
     *                               null); tests pass a known one to put something in the way of a rename
     */
    public function __construct(private readonly ?string $suffix = null) {}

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
        $suffix = $this->suffix ?? '.tmp-'.bin2hex(random_bytes(4));
        $temporary = [];
        /** @var array<string, string> $backups the previous file of each name, moved aside */
        $backups = [];
        /** @var list<string> $swapped the names whose new file is in place */
        $swapped = [];
        try {
            foreach ($contents as $name => $content) {
                $temporary[$name] = "{$dir}/{$name}.jsonl{$suffix}";
                if (file_put_contents($temporary[$name], $content) === false) {
                    throw new RuntimeException("Could not write {$temporary[$name]}");
                }
            }
            foreach (array_keys($temporary) as $name) {
                if (is_file("{$dir}/{$name}.jsonl")) {
                    // Recorded only once moved: restore() must never move a backup that was not made.
                    self::move("{$dir}/{$name}.jsonl", "{$dir}/{$name}.jsonl{$suffix}.old");
                    $backups[$name] = "{$dir}/{$name}.jsonl{$suffix}.old";
                }
            }
            foreach ($temporary as $name => $path) {
                self::move($path, "{$dir}/{$name}.jsonl");
                unset($temporary[$name]);
                $swapped[] = $name;
            }
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage().self::restore($dir, $swapped, $backups), previous: $e);
        } finally {
            foreach ($temporary as $path) {
                File::delete($path);
            }
        }
        foreach ($backups as $backup) {
            File::delete($backup);
        }
    }

    /**
     * Puts the previous snapshot back after a failed swap: the new files of $swapped out, every backup to its name.
     * A backup that cannot be moved back stays where it is; the returned text, appended to the error, says which.
     *
     * @param  list<string>  $swapped
     * @param  array<string, string>  $backups
     */
    private static function restore(string $dir, array $swapped, array $backups): string
    {
        foreach ($swapped as $name) {
            File::delete("{$dir}/{$name}.jsonl");
        }
        $failed = [];
        foreach ($backups as $name => $backup) {
            try {
                self::move($backup, "{$dir}/{$name}.jsonl");
            } catch (RuntimeException $e) {
                $failed[] = $e->getMessage();
            }
        }

        return $failed === [] ? '; the previous snapshot is back in place'
            : '; the previous snapshot could not be put back, restore it by hand: '.implode('; ', $failed);
    }

    /** rename(), with a RuntimeException naming both paths when it fails. */
    private static function move(string $from, string $to): void
    {
        if (! @rename($from, $to)) {
            throw new RuntimeException("Could not rename {$from} to {$to}: ".(error_get_last()['message'] ?? 'unknown error'));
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
