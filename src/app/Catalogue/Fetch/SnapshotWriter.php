<?php

namespace App\Catalogue\Fetch;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Writes the catalogue snapshot files (format: database/catalogue/README.md), one JSON object per line with every key
 * of KEYS in that order, lines sorted by SORT, nested lists (a person's spells, a club's stadiums, an edition's
 * teams) in a fixed order, each line ending in "\n". The same rows always give the same bytes.
 *
 * A file is named by its id: its path under the catalogue directory without ".jsonl" ("people",
 * "openfootball/matches"). write() takes the rows of the files to write (a caller passes the ids and rows: the files
 * of one source, SOURCES, or any of KEYS) and writes only those. The files are written under temporary names first;
 * only when all are written are the previous files moved aside to backup names and the new ones renamed into place.
 * When a write or a rename fails, the new files are removed and the backups renamed back, so the previous snapshot
 * stays as it was; the backups are deleted only after all new files are in place. write() returns the row count and
 * byte size of every file it wrote.
 *
 * `retrieved` of a fact the committed file already holds, equal in every key but `retrieved`, is kept as committed
 * (carryRetrieved()), so a fetch over unchanged sources rewrites no byte.
 */
final class SnapshotWriter
{
    public const array KEYS = [
        'nations' => ['qid', 'name', 'fifa_code', 'confederation', 'sitelinks'],
        'stadiums' => ['qid', 'name', 'nation', 'city', 'capacity', 'opened_year', 'sitelinks'],
        'clubs' => ['qid', 'name', 'nation', 'city', 'founded_year', 'stadiums', 'sitelinks'],
        'people' => ['qid', 'name', 'born', 'nation', 'position', 'spells', 'sitelinks'],
        'national_teams' => ['qid', 'name', 'nation', 'gender', 'sitelinks'],
        'competitions' => ['qid', 'name', 'type', 'nation', 'sitelinks'],
        'editions' => ['qid', 'competition', 'season', 'start', 'end', 'winner', 'teams', 'ref', 'retrieved', 'sitelinks'],
        'team_names' => ['team', 'name', 'from', 'to', 'ref', 'retrieved'],
        'names' => ['qid', 'names'],
        'openfootball/matches' => ['competition', 'season', 'round', 'date', 'home', 'away', 'score', 'ht', 'et', 'pens', 'ref', 'retrieved'],
        'openfootball/goals' => ['match', 'team', 'scorer', 'scorer_name', 'minute', 'stoppage', 'penalty', 'own_goal', 'ref', 'retrieved'],
        'openfootball/squads' => ['competition', 'season', 'team', 'person', 'name', 'shirt', 'born', 'ref', 'retrieved'],
        'martj42/matches' => ['date', 'home', 'away', 'score', 'tournament', 'city', 'country', 'neutral', 'ref', 'retrieved'],
        'martj42/goals' => ['match', 'team', 'scorer', 'scorer_name', 'minute', 'penalty', 'own_goal', 'ref', 'retrieved'],
        'martj42/shootouts' => ['match', 'winner', 'first_shooter', 'ref', 'retrieved'],
        'martj42/team_names' => ['team', 'name', 'from', 'to', 'ref', 'retrieved'],
        'review' => ['source', 'ref', 'kind', 'name', 'team', 'date', 'reason', 'candidates'],
    ];

    /**
     * The files each source's fetch writes. review.jsonl is shared: each fetch rewrites its own source's lines and
     * passes the whole file, so it is on no source.
     */
    public const array SOURCES = [
        'wikidata' => ['nations', 'stadiums', 'clubs', 'people', 'national_teams', 'competitions', 'editions', 'team_names', 'names'],
        'openfootball' => ['openfootball/matches', 'openfootball/goals', 'openfootball/squads'],
        'martj42' => ['martj42/matches', 'martj42/goals', 'martj42/shootouts', 'martj42/team_names'],
    ];

    /**
     * The sort of the lines of each file: the columns compared in order, each as 'qid' (the QID's number: Q2 before
     * Q10), 'str' (strcmp) or 'nat' (strnatcmp: L9 before L10), a null after any value. The QID-keyed files sort by
     * QID number alone; the others by their natural key, the date first, then the ref, so the order is deterministic.
     */
    public const array SORT = [
        'nations' => ['qid' => 'qid'],
        'stadiums' => ['qid' => 'qid'],
        'clubs' => ['qid' => 'qid'],
        'people' => ['qid' => 'qid'],
        'national_teams' => ['qid' => 'qid'],
        'competitions' => ['qid' => 'qid'],
        'editions' => ['qid' => 'qid'],
        'names' => ['qid' => 'qid'],
        'team_names' => ['team' => 'qid', 'from' => 'str', 'to' => 'str', 'name' => 'str', 'ref' => 'nat'],
        'openfootball/matches' => ['date' => 'str', 'ref' => 'nat'],
        'openfootball/goals' => ['match' => 'nat', 'ref' => 'nat'],
        'openfootball/squads' => ['competition' => 'str', 'season' => 'str', 'team' => 'qid', 'ref' => 'nat'],
        'martj42/matches' => ['date' => 'str', 'ref' => 'nat'],
        'martj42/goals' => ['match' => 'nat', 'ref' => 'nat'],
        'martj42/shootouts' => ['match' => 'nat', 'ref' => 'nat'],
        'martj42/team_names' => ['team' => 'qid', 'from' => 'str', 'to' => 'str', 'name' => 'str', 'ref' => 'nat'],
        'review' => ['source' => 'str', 'ref' => 'nat', 'kind' => 'str', 'name' => 'str'],
    ];

    public const array SPELL_KEYS = ['team', 'start', 'end', 'loan', 'league_apps', 'league_goals', 'ref', 'retrieved'];

    public const array HOME_KEYS = ['stadium', 'from_year', 'to_year'];

    public const array EDITION_TEAM_KEYS = ['team', 'ref'];

    private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param  string|null  $suffix  the suffix of the temporary and backup names (".tmp-<8 random hex digits>" when
     *                               null); tests pass a known one to put something in the way of a rename
     */
    public function __construct(private readonly ?string $suffix = null) {}

    /**
     * The file content for one file id: every row reduced to its keys in order, sorted.
     *
     * @param  iterable<array<string, mixed>>  $rows  a generator is read once (a hundred thousand people are not held as arrays)
     */
    public static function encode(string $name, iterable $rows): string
    {
        $spec = self::SORT[$name] ?? throw new RuntimeException("Unknown snapshot file \"{$name}\"");
        if ($spec === ['qid' => 'qid']) {
            // One line per QID, the last row of a QID that comes twice; each row is kept only as its encoded line (a
            // hundred thousand people are 8 times smaller as lines than as arrays).
            $byNumber = [];
            foreach ($rows as $row) {
                $line = self::normalize($name, $row);
                $byNumber[self::number((string) $line['qid'])] = json_encode($line, self::FLAGS)."\n";
            }
            ksort($byNumber);

            return implode('', $byNumber);
        }
        $lines = array_map(fn (array $row) => self::normalize($name, $row), is_array($rows) ? $rows : iterator_to_array($rows, false));
        usort($lines, function (array $a, array $b) use ($spec) {
            foreach ($spec as $key => $how) {
                $cmp = self::compare($how, $a[$key], $b[$key]);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return 0;
        });

        return implode('', array_map(fn (array $line) => json_encode($line, self::FLAGS)."\n", $lines));
    }

    /** The number of a QID: Q2 before Q10. */
    public static function number(?string $qid): int
    {
        return $qid === null ? PHP_INT_MAX : (int) mb_substr($qid, 1);
    }

    /**
     * The file ids a source writes.
     *
     * @return list<string>
     */
    public static function filesOf(string $source): array
    {
        return self::SOURCES[$source] ?? throw new RuntimeException("Unknown snapshot source \"{$source}\"");
    }

    /**
     * Writes the given files, and only them, atomically.
     *
     * @param  array<string, list<array<string, mixed>>>  $files  the rows per file id of KEYS (the files of one source,
     *                                                            filesOf(), or any of them); a file with no rows is
     *                                                            written empty
     * @return array<string, array{rows: int, bytes: int}> the row count and byte size of every file written, keyed by
     *                                                     its path under $dir ("people.jsonl", "openfootball/matches.jsonl")
     */
    public function write(string $dir, array $files): array
    {
        $contents = [];
        foreach ($files as $name => $rows) {
            if (! isset(self::KEYS[$name])) {
                throw new RuntimeException("Unknown snapshot file \"{$name}\"");
            }
            $contents[$name] = self::encode($name, self::carryRetrieved($name, $rows, self::committed($dir, $name)));
        }

        return $this->replace($dir, $contents);
    }

    /**
     * Puts the given contents in place of the files, byte for byte as given, with the same all or nothing swap as
     * write(), which ends here.
     *
     * @param  array<string, string>  $contents  the content per file id of KEYS
     * @return array<string, array{rows: int, bytes: int}> as write() returns it
     */
    public function replace(string $dir, array $contents): array
    {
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
                File::ensureDirectoryExists(dirname($temporary[$name]));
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

        $written = [];
        foreach ($contents as $name => $content) {
            $written["{$name}.jsonl"] = ['rows' => mb_substr_count($content, "\n"), 'bytes' => mb_strlen($content, '8bit')];
        }

        return $written;
    }

    /**
     * The rows of the committed file, [] when it is missing or not JSON Lines.
     *
     * @return list<array<string, mixed>>
     */
    private static function committed(string $dir, string $name): array
    {
        $path = "{$dir}/{$name}.jsonl";
        if (! is_file($path)) {
            return [];
        }
        $rows = [];
        foreach (File::lines($path) as $line) {
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row) || array_is_list($row)) {
                return [];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Gives every fact the `retrieved` of the committed fact equal to it in every key but `retrieved`: a row of a file
     * with a `retrieved` key, a spell of a person. Anything else keeps the `retrieved` it came with.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $committed
     * @return list<array<string, mixed>>
     */
    private static function carryRetrieved(string $name, array $rows, array $committed): array
    {
        if ($committed === []) {
            return $rows;
        }
        $old = array_map(fn (array $row) => self::normalize($name, $row), $committed);
        if ($name === 'people') {
            $spells = [];
            foreach ($old as $person) {
                foreach ((array) $person['spells'] as $spell) {
                    $spells[$person['qid']][self::identity((array) $spell)] = $spell['retrieved'];
                }
            }
            foreach ($rows as $i => $row) {
                foreach ((array) ($row['spells'] ?? []) as $j => $spell) {
                    $spell = self::only((array) $spell, self::SPELL_KEYS);
                    $kept = $spells[$row['qid'] ?? ''][self::identity($spell)] ?? null;
                    if ($kept !== null) {
                        $rows[$i]['spells'][$j]['retrieved'] = $kept;
                    }
                }
            }

            return $rows;
        }
        if (! in_array('retrieved', self::KEYS[$name], true)) {
            return $rows;
        }
        $known = [];
        foreach ($old as $row) {
            $known[self::identity($row)] = $row['retrieved'];
        }
        foreach ($rows as $i => $row) {
            $kept = $known[self::identity(self::normalize($name, $row))] ?? null;
            if ($kept !== null) {
                $rows[$i]['retrieved'] = $kept;
            }
        }

        return $rows;
    }

    /**
     * The JSON of a fact without its `retrieved`, the key two facts are equal by.
     *
     * @param  array<string, mixed>  $fact
     */
    private static function identity(array $fact): string
    {
        unset($fact['retrieved']);

        return json_encode($fact, self::FLAGS);
    }

    /**
     * A row reduced to its keys in order, with its nested lists reduced and ordered.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function normalize(string $name, array $row): array
    {
        $line = self::only($row, self::KEYS[$name]);
        if ($name === 'people') {
            $line['spells'] = self::spells((array) $line['spells']);
        } elseif ($name === 'clubs') {
            $line['stadiums'] = self::homes((array) $line['stadiums']);
        } elseif ($name === 'editions') {
            $line['winner'] = is_array($line['winner']) ? self::only($line['winner'], self::EDITION_TEAM_KEYS) : null;
            $line['teams'] = self::editionTeams((array) $line['teams']);
        }

        return $line;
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
     * Spells by start year (nulls last), start, end (nulls last), team QID number, loan, apps, goals, ref.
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
            ?: self::number($a['team']) <=> self::number($b['team'])
            ?: (bool) $a['loan'] <=> (bool) $b['loan']
            ?: self::nullsLast($a['league_apps'], $b['league_apps'])
            ?: self::nullsLast($a['league_goals'], $b['league_goals'])
            ?: self::nullsLast($a['ref'], $b['ref']));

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
     * An edition's teams by team QID number, then ref.
     *
     * @param  array<int|string, mixed>  $teams
     * @return list<array<string, mixed>>
     */
    private static function editionTeams(array $teams): array
    {
        $teams = array_map(fn ($team) => self::only((array) $team, self::EDITION_TEAM_KEYS), array_values($teams));
        usort($teams, fn (array $a, array $b) => self::number($a['team']) <=> self::number($b['team'])
            ?: self::nullsLast($a['ref'], $b['ref']));

        return $teams;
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

    /** Compares two values as $how says ('qid', 'str' or 'nat'), a null after any value. */
    private static function compare(string $how, mixed $a, mixed $b): int
    {
        if ($a === null || $b === null) {
            return self::nullsLast($a, $b);
        }

        return match ($how) {
            'qid' => self::number((string) $a) <=> self::number((string) $b),
            'nat' => strnatcmp((string) $a, (string) $b),
            default => strcmp((string) $a, (string) $b) <=> 0,
        };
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
