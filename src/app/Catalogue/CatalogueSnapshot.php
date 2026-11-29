<?php

namespace App\Catalogue;

use App\Content\ContentPack;
use App\Enums\Confederation;
use App\Enums\EntityKind;
use App\Enums\Position;
use App\Models\Entity;
use App\Support\TextNormalizer;
use JsonException;

/**
 * The Wikidata catalogue snapshot (database/catalogue, format in its README.md): four JSON Lines files, one entity
 * per line, sorted by the QID's number. load() reads them and checks everything in one pass, so errors() lists
 * every problem at once. checkDatabase() adds the errors that depend on what is stored and on the content pack
 * (config content.path), which owns the names and aliases of its entities; catalogue:sync, CatalogueSeeder and
 * CatalogueSync::run() call it before a sync, and it runs once per snapshot.
 */
final class CatalogueSnapshot
{
    /** The files in load and sync order (a reference always points at an earlier file), with their entity kind. */
    public const array FILES = [
        'nations' => EntityKind::Nation,
        'stadiums' => EntityKind::Stadium,
        'clubs' => EntityKind::Club,
        'people' => EntityKind::Person,
    ];

    /** The keys of a line of each file, all present, in this order. */
    public const array KEYS = [
        'nations' => ['qid', 'name', 'fifa_code', 'confederation'],
        'stadiums' => ['qid', 'name', 'nation', 'city', 'capacity', 'opened_year'],
        'clubs' => ['qid', 'name', 'nation', 'city', 'founded_year', 'stadiums'],
        'people' => ['qid', 'name', 'born', 'nation', 'position', 'spells'],
    ];

    /** A Wikidata date cut to its precision: day, month or year. */
    public const string DATE = '/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/';

    /** Range of the smallint year columns. */
    public const int YEAR_MIN = -32768;

    public const int YEAR_MAX = 32767;

    /** stadiums.capacity is an unsigned int. */
    public const int CAPACITY_MAX = 4294967295;

    /** The length of entity_aliases.alias_norm. */
    public const int NAME_NORM_MAX = 150;

    private const array CLUB_STADIUM_KEYS = ['stadium', 'from_year', 'to_year'];

    private const array SPELL_KEYS = ['club', 'start', 'end', 'loan'];

    private const string QID = '/^Q[1-9][0-9]*$/';

    /** QIDs per database query of checkDatabase(). */
    private const int CHUNK = 1000;

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, list<array<string, mixed>>> lines with a valid qid and the right keys, by file */
    private array $lines = ['nations' => [], 'stadiums' => [], 'clubs' => [], 'people' => []];

    /** @var array<string, string> the file each QID is in */
    private array $fileOf = [];

    /** @var array<string, string>|null names of the content pack's entities by QID, set by checkDatabase() */
    private ?array $packNames = null;

    private function __construct() {}

    public static function load(string $dir): self
    {
        $snapshot = new self;
        foreach (array_keys(self::FILES) as $file) {
            $snapshot->read(mb_rtrim($dir, '/')."/$file.jsonl", $file);
        }

        return $snapshot;
    }

    /**
     * A snapshot date string as stored: the date when it has day precision (else null) and its year (null for null).
     *
     * @return array{?string, ?int}
     */
    public static function date(?string $value): array
    {
        if ($value === null || preg_match(self::DATE, $value, $m) !== 1) {
            return [null, null];
        }

        return [isset($m[3]) ? $value : null, (int) $m[1]];
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return array_values(array_unique($this->errors));
    }

    /**
     * The lines of one file (a key of FILES).
     *
     * @return list<array<string, mixed>>
     */
    public function lines(string $file): array
    {
        return $this->lines[$file];
    }

    /**
     * Names of the content pack's entities by QID: catalogue:sync never renames them nor touches their aliases.
     *
     * @return array<string, string>
     */
    public function packNames(): array
    {
        if ($this->packNames === null) {
            $this->checkDatabase();
        }

        return $this->packNames ?? [];
    }

    /**
     * Adds the errors that depend on the database and the content pack: a pack with errors (ContentPack::load()
     * and checkDatabase()), a QID stored with another kind (an entity keeps its kind, EntityWriter::syncCatalogue()
     * refuses the change), and a QID the pack lists with another kind. Runs once per snapshot: a second call (the
     * command or seeder checks first, then CatalogueSync::run()) reads nothing again.
     */
    public function checkDatabase(): void
    {
        if ($this->packNames !== null) {
            return;
        }
        $pack = ContentPack::load((string) config('content.path'));
        $pack->checkDatabase();
        foreach ($pack->errors() as $error) {
            $this->errors[] = "content pack: $error";
        }
        $packKinds = [];
        $this->packNames = [];
        foreach ($pack->entities() as $entity) {
            if (is_string($entity['qid'] ?? null) && is_string($entity['kind'] ?? null) && is_string($entity['name'] ?? null)) {
                $packKinds[$entity['qid']] ??= $entity['kind'];
                $this->packNames[$entity['qid']] ??= $entity['name'];
            }
        }

        foreach (self::FILES as $file => $kind) {
            foreach (array_chunk($this->lines[$file], self::CHUNK) as $lines) {
                $stored = Entity::query()->whereIn('wikidata_qid', array_column($lines, 'qid'))->get(['wikidata_qid', 'kind'])
                    ->mapWithKeys(fn (Entity $e) => [(string) $e->wikidata_qid => $e->kind])->all();
                foreach ($lines as $line) {
                    $qid = $line['qid'];
                    if (isset($stored[$qid]) && $stored[$qid] !== $kind) {
                        $this->errors[] = "$file.jsonl: \"$qid\" is a {$stored[$qid]->value} in the database, not a {$kind->value}";
                    }
                    if (isset($packKinds[$qid]) && $packKinds[$qid] !== $kind->value) {
                        $this->errors[] = "$file.jsonl: \"$qid\" is a {$packKinds[$qid]} in the content pack (entities.json), not a {$kind->value}";
                    }
                }
            }
        }
    }

    private static function number(string $qid): int
    {
        return (int) mb_substr($qid, 1);
    }

    private function read(string $path, string $file): void
    {
        if (! is_file($path)) {
            $this->errors[] = "$file.jsonl: missing";

            return;
        }

        $content = (string) file_get_contents($path);
        if ($content === '') {
            return;
        }
        $complete = str_ends_with($content, "\n");
        $previous = null;
        foreach (explode("\n", $complete ? mb_substr($content, 0, -1) : $content) as $i => $text) {
            $previous = $this->line($file, $i + 1, $text, $previous);
        }
        if (! $complete) {
            $this->errors[] = "$file.jsonl: the last line does not end in a newline";
        }
    }

    /**
     * Checks one line; returns the QID the next line must come after (this one's when valid, else $previous).
     */
    private function line(string $file, int $number, string $text, ?string $previous): ?string
    {
        $at = "$file.jsonl line $number";
        if ($text === '') {
            $this->errors[] = "$at: empty line";

            return $previous;
        }
        try {
            $line = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->errors[] = "$at: not valid JSON ({$e->getMessage()})";

            return $previous;
        }
        if (! is_array($line) || array_is_list($line)) {
            $this->errors[] = "$at: not a JSON object";

            return $previous;
        }

        $qid = $line['qid'] ?? null;
        if (! is_string($qid) || preg_match(self::QID, $qid) !== 1) {
            $this->errors[] = "$at: invalid qid ".$this->show($qid);
            $qid = null;
        } else {
            $at .= " ($qid)";
            if ($previous !== null && self::number($qid) <= self::number($previous)) {
                $this->errors[] = $qid === $previous ? "$at: duplicate qid \"$qid\"" : "$at: \"$qid\" is not sorted by its number (after \"$previous\")";
            }
            $other = $this->fileOf[$qid] ?? null;
            if ($other !== null && $other !== $file) {
                $this->errors[] = "$at: \"$qid\" is also in $other.jsonl";
            } elseif ($other === null) {
                $this->fileOf[$qid] = $file;
            } elseif ($qid !== $previous) {
                $this->errors[] = "$at: duplicate qid \"$qid\"";
            }
        }

        if (array_keys($line) !== self::KEYS[$file]) {
            $this->errors[] = "$at: keys must be exactly ".implode(', ', self::KEYS[$file]).' in this order';

            return $qid ?? $previous;
        }

        $norm = $this->isText($line['name'], 150) ? TextNormalizer::norm($line['name']) : null;
        if ($norm === null) {
            $this->errors[] = "$at: name must be text of 1 to 150 characters";
        } elseif ($norm === '') {
            // EntityWriter::syncCatalogue() refuses it: the name alias would have an empty alias_norm.
            $this->errors[] = "$at: name ".$this->show($line['name']).' has no letter or digit left after TextNormalizer::norm()';
        } elseif (mb_strlen($norm) > self::NAME_NORM_MAX) {
            // norm() can lengthen a name (ß to ss, æ to ae, љ to lj); EntityWriter::syncCatalogue() refuses it too.
            $this->errors[] = "$at: name ".$this->show($line['name']).' is '.mb_strlen($norm).' characters long after TextNormalizer::norm(), more than '.self::NAME_NORM_MAX;
        }
        switch ($file) {
            case 'nations':
                $this->checkNation($at, $line);
                break;
            case 'stadiums':
                $this->checkStadium($at, $line);
                break;
            case 'clubs':
                $this->checkClub($at, $line);
                break;
            default:
                $this->checkPerson($at, $line);
        }
        if ($qid !== null) {
            $this->lines[$file][] = $line;
        }

        return $qid ?? $previous;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkNation(string $at, array $line): void
    {
        $this->checkFifaCode($at, $line['fifa_code']);
        $confederation = $line['confederation'];
        if ($confederation !== null && (! is_string($confederation) || Confederation::tryFrom($confederation) === null)) {
            $values = implode(', ', array_map(fn (Confederation $c) => $c->value, Confederation::cases()));
            $this->errors[] = "$at: confederation must be $values or null, got ".$this->show($confederation);
        }
    }

    private function checkFifaCode(string $at, mixed $code): void
    {
        if ($code === null) {
            return;
        }
        if (! is_string($code) || preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            $this->errors[] = "$at: fifa_code must be 3 letters A to Z or null, got ".$this->show($code);

            return;
        }
        foreach ($this->lines['nations'] as $nation) {
            if ($nation['fifa_code'] === $code) {
                $this->errors[] = "$at: fifa_code \"$code\" is also the fifa_code of {$nation['qid']}";

                return;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkStadium(string $at, array $line): void
    {
        $this->checkRef($at, 'nation', $line['nation'], 'nations');
        $this->checkCity($at, $line['city']);
        $this->checkInt($at, 'capacity', $line['capacity'], 0, self::CAPACITY_MAX);
        $this->checkInt($at, 'opened_year', $line['opened_year'], self::YEAR_MIN, self::YEAR_MAX);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkClub(string $at, array $line): void
    {
        $this->checkRef($at, 'nation', $line['nation'], 'nations');
        $this->checkCity($at, $line['city']);
        $this->checkInt($at, 'founded_year', $line['founded_year'], self::YEAR_MIN, self::YEAR_MAX);

        $stadiums = $line['stadiums'];
        if (! is_array($stadiums) || ! array_is_list($stadiums)) {
            $this->errors[] = "$at: stadiums must be a list";

            return;
        }
        foreach ($stadiums as $i => $row) {
            $where = 'stadium '.($i + 1);
            if (! is_array($row) || array_keys($row) !== self::CLUB_STADIUM_KEYS) {
                $this->errors[] = "$at: $where must be an object with exactly the keys ".implode(', ', self::CLUB_STADIUM_KEYS);

                continue;
            }
            if (! is_string($row['stadium']) || ($this->fileOf[$row['stadium']] ?? null) !== 'stadiums') {
                $this->errors[] = "$at: $where has unknown stadium ".$this->show($row['stadium']);
            }
            $this->checkInt($at, "$where from_year", $row['from_year'], self::YEAR_MIN, self::YEAR_MAX);
            $this->checkInt($at, "$where to_year", $row['to_year'], self::YEAR_MIN, self::YEAR_MAX);
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkPerson(string $at, array $line): void
    {
        $this->checkDate($at, 'born', $line['born']);
        $this->checkRef($at, 'nation', $line['nation'], 'nations');
        $position = $line['position'];
        if ($position !== null && (! is_string($position) || Position::tryFrom($position) === null)) {
            $values = implode(', ', array_map(fn (Position $p) => $p->value, Position::cases()));
            $this->errors[] = "$at: position must be $values or null, got ".$this->show($position);
        }

        $spells = $line['spells'];
        if (! is_array($spells) || ! array_is_list($spells)) {
            $this->errors[] = "$at: spells must be a list";

            return;
        }
        foreach ($spells as $i => $spell) {
            $where = 'spell '.($i + 1);
            if (! is_array($spell) || array_keys($spell) !== self::SPELL_KEYS) {
                $this->errors[] = "$at: $where must be an object with exactly the keys ".implode(', ', self::SPELL_KEYS);

                continue;
            }
            if (! is_string($spell['club']) || ($this->fileOf[$spell['club']] ?? null) !== 'clubs') {
                $this->errors[] = "$at: $where has unknown club ".$this->show($spell['club']);
            }
            $this->checkDate($at, "$where start", $spell['start']);
            $this->checkDate($at, "$where end", $spell['end']);
            if (! is_bool($spell['loan'])) {
                $this->errors[] = "$at: $where loan must be true or false";
            }
        }
    }

    /** A reference to an entity of an earlier file, or null. */
    private function checkRef(string $at, string $key, mixed $value, string $file): void
    {
        if ($value !== null && (! is_string($value) || ($this->fileOf[$value] ?? null) !== $file)) {
            $this->errors[] = "$at: unknown $key ".$this->show($value);
        }
    }

    private function checkCity(string $at, mixed $value): void
    {
        if ($value !== null && ! $this->isText($value, 100)) {
            $this->errors[] = "$at: city must be text of 1 to 100 characters or null";
        }
    }

    private function checkInt(string $at, string $key, mixed $value, int $min, int $max): void
    {
        if ($value !== null && (! is_int($value) || $value < $min || $value > $max)) {
            $this->errors[] = "$at: $key must be a whole number from $min to $max or null, got ".$this->show($value);
        }
    }

    private function checkDate(string $at, string $key, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        $valid = is_string($value) && preg_match(self::DATE, $value, $m) === 1
            && (! isset($m[2]) || ((int) $m[2] >= 1 && (int) $m[2] <= 12))
            && (! isset($m[3]) || checkdate((int) $m[2], (int) $m[3], (int) $m[1]));
        if (! $valid) {
            $this->errors[] = "$at: $key must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got ".$this->show($value);
        }
    }

    private function isText(mixed $value, int $max): bool
    {
        return is_string($value) && mb_trim($value) !== '' && mb_strlen($value) <= $max;
    }

    private function show(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'a value';
    }
}
