<?php

namespace App\Catalogue;

use App\Catalogue\Fetch\Competitions;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Content\ContentPack;
use App\Enums\CompetitionType;
use App\Enums\Confederation;
use App\Enums\DatePrecision;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\Position;
use App\Enums\TeamGender;
use App\Models\Entity;
use App\Support\TextNormalizer;
use Generator;
use InvalidArgumentException;
use JsonException;

/**
 * The catalogue snapshot (database/catalogue, format in its README.md): JSON Lines files, one fact or entity per line,
 * and the hand-reviewed identity-overrides.jsonl and team-name-links.json. load() reads them all and checks everything
 * in one pass, so errors() lists every problem at once: the keys of every line (in order), the types, the dates, and
 * every reference to another file (a QID of an earlier file, a match by its ref). checkDatabase() adds the errors that
 * depend on what is stored and on the content pack (config content.path), which owns the names and aliases of its
 * entities; catalogue:sync, CatalogueSeeder and CatalogueSync::run() call it before a sync, and it runs once per
 * snapshot.
 *
 * The files are streamed: load() reads each line once and keeps only what the checks need while it reads (the QIDs and
 * the match refs seen so far), freed when it is done, so the snapshot holds no line. stream(), chunks() and lines()
 * read a file again from disk; a sync walks the big files with stream() or chunks() and never holds one whole.
 *
 * nations, stadiums, clubs and people are required. Every other file is optional: a snapshot without it (one from
 * before #24) loads and syncs as before, has() says whether a file is there, and a reference to a file that is not
 * there is an unknown reference.
 */
final class CatalogueSnapshot
{
    /** The entity files in load and sync order (a reference always points at an earlier file), with their entity kind. */
    public const array FILES = [
        'nations' => EntityKind::Nation,
        'stadiums' => EntityKind::Stadium,
        'clubs' => EntityKind::Club,
        'national_teams' => EntityKind::NationalTeam,
        'competitions' => EntityKind::Competition,
        'editions' => EntityKind::Edition,
        'people' => EntityKind::Person,
    ];

    /** The files every snapshot has. */
    public const array REQUIRED = ['nations', 'stadiums', 'clubs', 'people'];

    /** The other files, in load order: facts and references, no entities. */
    public const array FACT_FILES = [
        'team_names', 'names', 'openfootball/matches', 'openfootball/goals', 'openfootball/squads',
        'martj42/matches', 'martj42/goals', 'martj42/shootouts', 'martj42/team_names', 'review', 'identity-overrides',
    ];

    /** The keys of a line of each file, all present, in this order: the files SnapshotWriter writes, and the overrides. */
    public const array KEYS = [...SnapshotWriter::KEYS, 'identity-overrides' => ['source', 'ref', 'qid', 'evidence']];

    /** A Wikidata date cut to its precision: day, month or year. */
    public const string DATE = '/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/';

    /** Range of the smallint year columns. */
    public const int YEAR_MIN = -32768;

    public const int YEAR_MAX = 32767;

    /** stadiums.capacity is an unsigned int. */
    public const int CAPACITY_MAX = 4294967295;

    /** The length of entity_aliases.alias_norm. */
    public const int NAME_NORM_MAX = 150;

    /** The largest score, apps, goals or sitelink count: an unsigned smallint. */
    private const int COUNT_MAX = 65535;

    /** review.jsonl: what a line is about and why it is on the list. */
    private const array REVIEW_KINDS = ['person', 'club', 'national_team', 'match', 'goal', 'winner'];

    private const array REVIEW_REASONS = ['unresolved', 'ambiguous', 'conflicting', 'unresolved_team', 'duplicate', 'undated', 'unreadable'];

    private const array CLUB_STADIUM_KEYS = ['stadium', 'from_year', 'to_year'];

    private const array WINNER_KEYS = ['team', 'ref'];

    private const string QID = '/^Q[1-9][0-9]*$/';

    /** QIDs per database query of checkDatabase(). */
    private const int CHUNK = 1000;

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, true> the files that exist */
    private array $present = [];

    /** @var array<string, string> the file each QID is in (load() only) */
    private array $fileOf = [];

    /** @var array<string, string> the QID of the first nation with each fifa_code (load() only) */
    private array $fifaCodes = [];

    /** @var array<string, array<string, array{home: mixed, away: mixed}>> source => ref => the two teams of each match line */
    private array $matches = ['openfootball' => [], 'martj42' => []];

    /** @var array<string, string> "competition QID|season" => the QID of the edition that has it */
    private array $editionOf = [];

    /** @var array<string, int> "what|key" => the line a duplicate-checked fact was first on */
    private array $seen = [];

    /** @var array<string, string>|null names of the content pack's entities by QID, set by checkDatabase() */
    private ?array $packNames = null;

    private function __construct(private readonly string $dir) {}

    public static function load(string $dir): self
    {
        $dir = mb_rtrim($dir, '/');
        $snapshot = new self($dir);
        foreach ([...array_keys(self::FILES), ...self::FACT_FILES] as $file) {
            $snapshot->read("$dir/$file.jsonl", $file);
        }
        $snapshot->readLinks("$dir/team-name-links.json");
        // What the checks needed while reading; nothing reads it after load().
        $snapshot->fileOf = $snapshot->fifaCodes = $snapshot->matches = $snapshot->editionOf = $snapshot->seen = [];

        return $snapshot;
    }

    /**
     * A snapshot date string as stored: the date when it has day precision (`on`, else null), its year and month (the
     * month when it has month or day precision) and its precision; all null for null or text that is no date.
     *
     * @return array{on: ?string, year: ?int, month: ?int, precision: ?DatePrecision}
     */
    public static function date(?string $value): array
    {
        if ($value === null || preg_match(self::DATE, $value, $m) !== 1) {
            return ['on' => null, 'year' => null, 'month' => null, 'precision' => null];
        }

        return [
            'on' => isset($m[3]) ? $value : null,
            'year' => (int) $m[1],
            'month' => isset($m[2]) ? (int) $m[2] : null,
            'precision' => isset($m[3]) ? DatePrecision::Day : (isset($m[2]) ? DatePrecision::Month : DatePrecision::Year),
        ];
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return array_values(array_unique($this->errors));
    }

    /** Whether the file (a key of FILES or a FACT_FILES entry) is in the snapshot directory. */
    public function has(string $file): bool
    {
        return isset($this->present[$file]);
    }

    /** The snapshot directory. */
    public function path(): string
    {
        return $this->dir;
    }

    /**
     * The lines of one file (a key of FILES or a FACT_FILES entry) that have the right keys (an entity file's also a
     * valid QID), read from disk one at a time; none for a file that is not there. A line with another problem is still
     * here: errors() names it.
     *
     * @return Generator<int, array<string, mixed>> keyed by line number
     */
    public function stream(string $file): Generator
    {
        $path = "$this->dir/$file.jsonl";
        if (! isset($this->present[$file]) || ! is_file($path)) {
            return;
        }
        $keys = self::KEYS[$file];
        $entity = isset(self::FILES[$file]);
        foreach (JsonLines::lines($path) as $number => $text) {
            try {
                $line = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (! is_array($line) || array_is_list($line) || array_keys($line) !== $keys) {
                continue;
            }
            if ($entity && (! is_string($line['qid'] ?? null) || preg_match(self::QID, $line['qid']) !== 1)) {
                continue;
            }
            yield $number => $line;
        }
    }

    /**
     * stream() in lists of $size lines.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function chunks(string $file, int $size = self::CHUNK): Generator
    {
        return JsonLines::chunks($this->stream($file), $size);
    }

    /**
     * The lines of one file as a list: for small files and tests, a big file (people.jsonl) is read whole. A sync uses
     * stream() or chunks().
     *
     * @return list<array<string, mixed>>
     */
    public function lines(string $file): array
    {
        return iterator_to_array($this->stream($file), false);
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
     * refuses the change), a QID the pack lists with another kind and a pack competition of another type. Runs once
     * per snapshot: a second call (the command or seeder checks first, then CatalogueSync::run()) reads nothing again.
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
        $packTypes = [];
        $this->packNames = [];
        foreach ($pack->entities() as $entity) {
            if (is_string($entity['qid'] ?? null) && is_string($entity['kind'] ?? null) && is_string($entity['name'] ?? null)) {
                $packKinds[$entity['qid']] ??= $entity['kind'];
                $this->packNames[$entity['qid']] ??= $entity['name'];
                if ($entity['kind'] === EntityKind::Competition->value && is_string($entity['type'] ?? null)) {
                    $packTypes[$entity['qid']] ??= $entity['type'];
                }
            }
        }

        foreach (self::FILES as $file => $kind) {
            foreach ($this->chunks($file) as $lines) {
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

        foreach ($this->stream('competitions') as $line) {
            $type = $packTypes[$line['qid']] ?? null;
            if ($type !== null && $type !== $line['type']) {
                $this->errors[] = "competitions.jsonl: \"{$line['qid']}\" is ".$this->article($line['type'])." {$line['type']} in the snapshot but ".$this->article($type)." $type in the content pack (entities.json)";
            }
        }
    }

    private static function number(string $qid): int
    {
        return (int) mb_substr($qid, 1);
    }

    private function article(mixed $word): string
    {
        return is_string($word) && str_contains('aeiou', mb_substr($word, 0, 1)) ? 'an' : 'a';
    }

    private function read(string $path, string $file): void
    {
        if (! is_file($path)) {
            if (in_array($file, self::REQUIRED, true)) {
                $this->errors[] = "$file.jsonl: missing";
            }

            return;
        }
        $this->present[$file] = true;

        $previous = null;
        $lines = JsonLines::lines($path);
        foreach ($lines as $number => $text) {
            $previous = $this->line($file, $number, $text, $previous);
        }
        if (! $lines->getReturn()) {
            $this->errors[] = "$file.jsonl: the last line does not end in a newline";
        }
    }

    /** team-name-links.json (hand-reviewed, read by the fetch): a list of {state, team, name}. */
    private function readLinks(string $path): void
    {
        if (! is_file($path)) {
            return;
        }
        try {
            $links = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->errors[] = "team-name-links.json: not valid JSON ({$e->getMessage()})";

            return;
        }
        if (! is_array($links) || ! array_is_list($links)) {
            $this->errors[] = 'team-name-links.json: must be a list';

            return;
        }
        foreach ($links as $i => $link) {
            $at = 'team-name-links.json entry '.($i + 1);
            if (! is_array($link) || array_keys($link) !== ['state', 'team', 'name']) {
                $this->errors[] = "$at: must be an object with exactly the keys state, team, name";

                continue;
            }
            foreach (['state', 'team'] as $key) {
                if (! is_string($link[$key]) || preg_match(self::QID, $link[$key]) !== 1) {
                    $this->errors[] = "$at: $key must be a QID, got ".$this->show($link[$key]);
                }
            }
            $this->checkText($at, 'name', $link['name'], 150);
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

        if (! isset(self::FILES[$file])) {
            if (array_keys($line) !== self::KEYS[$file]) {
                $this->errors[] = "$at: keys must be exactly ".implode(', ', self::KEYS[$file]).' in this order';

                return $previous;
            }
            $this->checkFact($file, $at, $number, $line);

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

        if ($file !== 'editions') {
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
            case 'national_teams':
                $this->checkNationalTeam($at, $line);
                break;
            case 'competitions':
                $this->checkCompetition($at, $line);
                break;
            case 'editions':
                $this->checkEdition($at, $line, $qid);
                break;
            default:
                $this->checkPerson($at, $line);
        }
        $this->checkSitelinks($at, $line['sitelinks']);
        if ($qid !== null && $file === 'nations' && is_string($line['fifa_code'])) {
            $this->fifaCodes[$line['fifa_code']] ??= $qid;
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
        if (isset($this->fifaCodes[$code])) {
            $this->errors[] = "$at: fifa_code \"$code\" is also the fifa_code of {$this->fifaCodes[$code]}";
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
    private function checkNationalTeam(string $at, array $line): void
    {
        $this->checkRef($at, 'nation', $line['nation'], 'nations');
        if (! is_string($line['gender']) || TeamGender::tryFrom($line['gender']) === null) {
            $this->errors[] = "$at: gender must be men or women, got ".$this->show($line['gender']);
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkCompetition(string $at, array $line): void
    {
        $this->checkRef($at, 'nation', $line['nation'], 'nations');
        if (! is_string($line['type']) || CompetitionType::tryFrom($line['type']) === null) {
            $values = array_map(fn (CompetitionType $t) => $t->value, CompetitionType::cases());
            $this->errors[] = "$at: type must be ".$this->either($values).', got '.$this->show($line['type']);
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkEdition(string $at, array $line, ?string $qid): void
    {
        $competition = $line['competition'];
        if (! is_string($competition) || ($this->fileOf[$competition] ?? null) !== 'competitions') {
            $this->errors[] = "$at: unknown competition ".$this->show($competition);
        }
        $this->checkSeason($at, $line['season']);
        if (is_string($competition) && is_string($line['season'])) {
            $key = "$competition|{$line['season']}";
            if (isset($this->editionOf[$key])) {
                $this->errors[] = "$at: the season \"{$line['season']}\" of \"$competition\" is also the season of {$this->editionOf[$key]}";
            } elseif ($qid !== null) {
                $this->editionOf[$key] = $qid;
            }
        }
        $this->checkDate($at, 'start', $line['start']);
        $this->checkDate($at, 'end', $line['end']);

        $winner = $line['winner'];
        if ($winner !== null) {
            if (! is_array($winner) || array_keys($winner) !== self::WINNER_KEYS) {
                $this->errors[] = "$at: winner must be null or an object with exactly the keys team, ref";
            } else {
                if (! $this->isTeam($winner['team'])) {
                    $this->errors[] = "$at: winner has unknown team ".$this->show($winner['team']);
                }
                $this->checkText($at, 'winner ref', $winner['ref'], 255);
            }
        }

        $teams = $line['teams'];
        if (! is_array($teams) || ! array_is_list($teams)) {
            $this->errors[] = "$at: teams must be a list";
        } else {
            $listed = [];
            foreach ($teams as $i => $team) {
                $where = 'team '.($i + 1);
                if (! is_array($team) || array_keys($team) !== self::WINNER_KEYS) {
                    $this->errors[] = "$at: $where must be an object with exactly the keys team, ref";

                    continue;
                }
                if (! $this->isTeam($team['team'])) {
                    $this->errors[] = "$at: $where has unknown team ".$this->show($team['team']);
                } elseif (isset($listed[$team['team']])) {
                    $this->errors[] = "$at: $where \"{$team['team']}\" is listed twice";
                }
                $listed[(string) $team['team']] = true;
                $this->checkText($at, "$where ref", $team['ref'], 255);
            }
        }
        $this->checkText($at, 'ref', $line['ref'], 255);
        $this->checkRetrieved($at, '', $line['retrieved']);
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
            if (! is_array($spell) || array_keys($spell) !== SnapshotWriter::SPELL_KEYS) {
                $this->errors[] = "$at: $where must be an object with exactly the keys ".implode(', ', SnapshotWriter::SPELL_KEYS);

                continue;
            }
            if (! $this->isTeam($spell['team'])) {
                $this->errors[] = "$at: $where has unknown team ".$this->show($spell['team']);
            }
            $this->checkDate($at, "$where start", $spell['start']);
            $this->checkDate($at, "$where end", $spell['end']);
            if (! is_bool($spell['loan'])) {
                $this->errors[] = "$at: $where loan must be true or false";
            }
            $this->checkInt($at, "$where league_apps", $spell['league_apps'], 0, self::COUNT_MAX);
            $this->checkInt($at, "$where league_goals", $spell['league_goals'], 0, self::COUNT_MAX);
            $this->checkText($at, "$where ref", $spell['ref'], 255);
            $this->checkRetrieved($at, "$where ", $spell['retrieved']);
        }
    }

    /**
     * The rules of the lines of a file that is not an entity file.
     *
     * @param  array<string, mixed>  $line
     */
    private function checkFact(string $file, string $at, int $number, array $line): void
    {
        switch ($file) {
            case 'team_names':
            case 'martj42/team_names':
                $this->checkTeamName($at, $line);
                break;
            case 'names':
                $this->checkNames($at, $line);
                break;
            case 'openfootball/matches':
                $this->checkOpenfootballMatch($at, $number, $line);
                break;
            case 'openfootball/goals':
                $this->checkGoal('openfootball', $file, $at, $line, true);
                break;
            case 'openfootball/squads':
                $this->checkSquad($at, $number, $line);
                break;
            case 'martj42/matches':
                $this->checkMartj42Match($at, $number, $line);
                break;
            case 'martj42/goals':
                $this->checkGoal('martj42', $file, $at, $line, false);
                break;
            case 'martj42/shootouts':
                $this->checkShootout($at, $number, $line);
                break;
            case 'review':
                $this->checkReview($at, $line);
                break;
            default:
                $this->checkOverride($at, $line);
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkTeamName(string $at, array $line): void
    {
        if (! $this->isTeam($line['team'])) {
            $this->errors[] = "$at: unknown team ".$this->show($line['team']);
        }
        $this->checkText($at, 'name', $line['name'], 150);
        $this->checkDate($at, 'from', $line['from']);
        $this->checkDate($at, 'to', $line['to']);
        $this->checkProvenance($at, $line);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkNames(string $at, array $line): void
    {
        $qid = $line['qid'];
        if (! is_string($qid) || ! in_array($this->fileOf[$qid] ?? null, ['people', 'clubs', 'national_teams'], true)) {
            $this->errors[] = "$at: unknown qid ".$this->show($qid).' (a person, club or national team is expected)';

            return;
        }
        $at .= " ($qid)";
        if (isset($this->seen["names|$qid"])) {
            $this->errors[] = "$at: duplicate qid \"$qid\"";
        }
        $this->seen["names|$qid"] = 1;
        $names = $line['names'];
        if (! is_array($names) || ! array_is_list($names) || $names === [] || array_filter($names, fn (mixed $n) => ! $this->isText($n, 150)) !== []) {
            $this->errors[] = "$at: names must be a list of 1 or more texts of 1 to 150 characters";
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkOpenfootballMatch(string $at, int $number, array $line): void
    {
        $this->checkCompetitionKey($at, $line['competition']);
        $this->checkSeason($at, $line['season']);
        $this->checkText($at, 'round', $line['round'], 100, true);
        $this->matchCommon('openfootball', $at, $number, $line);
        $this->checkDateInSeason($at, $line);
        $score = $line['score'];
        if (! $this->isPair($score) && ! ($score === null && $this->isPair($line['et']))) {
            $this->errors[] = "$at: score must be a [home, away] pair of whole numbers from 0 to ".self::COUNT_MAX.' (null only with et), got '.$this->show($score);
        }
        foreach (['ht', 'et', 'pens'] as $key) {
            if ($line[$key] !== null && ! $this->isPair($line[$key])) {
                $this->errors[] = "$at: $key must be a [home, away] pair of whole numbers from 0 to ".self::COUNT_MAX.' or null, got '.$this->show($line[$key]);
            }
        }
        $this->checkProvenance($at, $line);
        $this->uniqueRef('openfootball/matches', $at, $line['ref']);
    }

    /**
     * An openfootball match is dated in one of the years of its season.
     *
     * @param  array<string, mixed>  $line
     */
    private function checkDateInSeason(string $at, array $line): void
    {
        if (! is_string($line['season']) || ! is_string($line['date']) || ! $this->isDay($line['date'])) {
            return;
        }
        try {
            [$first, $last] = Season::years($line['season']);
        } catch (InvalidArgumentException) {
            return;
        }
        $year = (int) mb_substr($line['date'], 0, 4);
        if ($year < $first || $year > $last) {
            $this->errors[] = "$at: date {$line['date']} is outside the years $first to $last of the season {$line['season']}";
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkMartj42Match(string $at, int $number, array $line): void
    {
        $this->matchCommon('martj42', $at, $number, $line);
        if (! $this->isPair($line['score'])) {
            $this->errors[] = "$at: score must be a [home, away] pair of whole numbers from 0 to ".self::COUNT_MAX.', got '.$this->show($line['score']);
        }
        $this->checkText($at, 'tournament', $line['tournament'], 100);
        $this->checkText($at, 'city', $line['city'], 100, true);
        $this->checkText($at, 'country', $line['country'], 100, true);
        if ($line['neutral'] !== null && ! is_bool($line['neutral'])) {
            $this->errors[] = "$at: neutral must be true, false or null";
        }
        $this->checkProvenance($at, $line);
        $this->uniqueRef('martj42/matches', $at, $line['ref']);
    }

    /**
     * The date, the two teams and the duplicate rules both match files share; remembers the match by its ref.
     *
     * @param  array<string, mixed>  $line
     */
    private function matchCommon(string $source, string $at, int $number, array $line): void
    {
        $this->checkDay($at, 'date', $line['date']);
        foreach (['home', 'away'] as $side) {
            if (! $this->isTeam($line[$side])) {
                $this->errors[] = "$at: unknown $side team ".$this->show($line[$side]);
            }
        }
        if ($line['home'] === $line['away'] && is_string($line['home'])) {
            $this->errors[] = "$at: home and away are the same team \"{$line['home']}\"";
        }
        if (is_string($line['ref'])) {
            $this->matches[$source][$line['ref']] = ['home' => $line['home'], 'away' => $line['away']];
        }
        if (is_string($line['date']) && is_string($line['home']) && is_string($line['away'])) {
            $key = "$source|{$line['date']}|{$line['home']}|{$line['away']}";
            if (isset($this->seen[$key])) {
                $this->errors[] = "$at: the match on {$line['date']} of {$line['home']} and {$line['away']} is also on line {$this->seen[$key]}";
            }
            $this->seen[$key] ??= $number;
        }
    }

    /**
     * A goal line of either match file; $source and $file say which, $stoppage whether the file has the key.
     *
     * @param  array<string, mixed>  $line
     */
    private function checkGoal(string $source, string $file, string $at, array $line, bool $stoppage): void
    {
        $match = is_string($line['match']) ? ($this->matches[$source][$line['match']] ?? null) : null;
        if ($match === null) {
            $this->errors[] = "$at: unknown match ".$this->show($line['match']);
        }
        if (! $this->isTeam($line['team'])) {
            $this->errors[] = "$at: unknown team ".$this->show($line['team']);
        } elseif ($match !== null && ! in_array($line['team'], [$match['home'], $match['away']], true)) {
            $this->errors[] = "$at: team \"{$line['team']}\" is not one of the match's teams";
        }
        $scorer = $line['scorer'];
        if ($scorer !== null && (! is_string($scorer) || ($this->fileOf[$scorer] ?? null) !== 'people')) {
            $this->errors[] = "$at: unknown scorer ".$this->show($scorer);
        }
        $this->checkText($at, 'scorer_name', $line['scorer_name'], 150);
        $this->checkInt($at, 'minute', $line['minute'], 0, 255);
        if ($stoppage) {
            $this->checkInt($at, 'stoppage', $line['stoppage'], 0, 255);
        }
        foreach (['penalty', 'own_goal'] as $key) {
            if (! is_bool($line[$key])) {
                $this->errors[] = "$at: $key must be true or false";
            }
        }
        $this->checkProvenance($at, $line);
        $this->uniqueRef($file, $at, $line['ref']);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkSquad(string $at, int $number, array $line): void
    {
        $this->checkCompetitionKey($at, $line['competition']);
        $this->checkSeason($at, $line['season']);
        if (! $this->isTeam($line['team'])) {
            $this->errors[] = "$at: unknown team ".$this->show($line['team']);
        }
        $person = $line['person'];
        if ($person !== null && (! is_string($person) || ($this->fileOf[$person] ?? null) !== 'people')) {
            $this->errors[] = "$at: unknown person ".$this->show($person);
        } elseif (is_string($person) && is_string($line['team'])) {
            $key = "squad|{$line['competition']}|{$line['season']}|{$line['team']}|$person";
            if (isset($this->seen[$key])) {
                $this->errors[] = "$at: $person is also in the squad of {$line['team']} on line {$this->seen[$key]}";
            }
            $this->seen[$key] ??= $number;
        }
        $this->checkText($at, 'name', $line['name'], 150);
        $this->checkInt($at, 'shirt', $line['shirt'], 0, 255);
        $this->checkDate($at, 'born', $line['born']);
        $this->checkProvenance($at, $line);
        $this->uniqueRef('openfootball/squads', $at, $line['ref']);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkShootout(string $at, int $number, array $line): void
    {
        $match = is_string($line['match']) ? ($this->matches['martj42'][$line['match']] ?? null) : null;
        if ($match === null) {
            $this->errors[] = "$at: unknown match ".$this->show($line['match']);
        } else {
            $key = "shootout|{$line['match']}";
            if (isset($this->seen[$key])) {
                $this->errors[] = "$at: the match \"{$line['match']}\" has a shootout on line {$this->seen[$key]} already";
            }
            $this->seen[$key] ??= $number;
        }
        foreach (['winner' => false, 'first_shooter' => true] as $key => $nullable) {
            $team = $line[$key];
            if ($team === null && $nullable) {
                continue;
            }
            if (! $this->isTeam($team)) {
                $this->errors[] = "$at: unknown team ".$this->show($team);
            } elseif ($match !== null && ! in_array($team, [$match['home'], $match['away']], true)) {
                $this->errors[] = "$at: $key \"$team\" is not one of the match's teams";
            }
        }
        $this->checkProvenance($at, $line);
        $this->uniqueRef('martj42/shootouts', $at, $line['ref']);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkReview(string $at, array $line): void
    {
        $this->checkSource($at, $line['source']);
        $this->checkText($at, 'ref', $line['ref'], 255);
        $this->checkOneOf($at, 'kind', $line['kind'], self::REVIEW_KINDS);
        $this->checkText($at, 'name', $line['name'], 255);
        if ($line['team'] !== null && (! is_string($line['team']) || preg_match(self::QID, $line['team']) !== 1)) {
            $this->errors[] = "$at: team must be a QID or null, got ".$this->show($line['team']);
        }
        $this->checkDate($at, 'date', $line['date']);
        $this->checkOneOf($at, 'reason', $line['reason'], self::REVIEW_REASONS);
        $candidates = $line['candidates'];
        if (! is_array($candidates) || ! array_is_list($candidates)
            || array_filter($candidates, fn (mixed $c) => ! is_string($c) || preg_match(self::QID, $c) !== 1) !== []) {
            $this->errors[] = "$at: candidates must be a list of QIDs";
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function checkOverride(string $at, array $line): void
    {
        $this->checkSource($at, $line['source']);
        $this->checkText($at, 'ref', $line['ref'], 255);
        if (! is_string($line['qid']) || ! isset($this->fileOf[$line['qid']])) {
            $this->errors[] = "$at: unknown qid ".$this->show($line['qid']);
        }
        if (! is_string($line['evidence']) || preg_match('#^https://\S+$#', $line['evidence']) !== 1) {
            $this->errors[] = "$at: evidence must be an https URL, got ".$this->show($line['evidence']);
        }
    }

    private function checkSource(string $at, mixed $value): void
    {
        $this->checkOneOf($at, 'source', $value, array_map(fn (FactSource $s) => $s->value, FactSource::cases()));
    }

    /**
     * @param  list<string>  $values
     */
    private function checkOneOf(string $at, string $key, mixed $value, array $values): void
    {
        if (! is_string($value) || ! in_array($value, $values, true)) {
            $this->errors[] = "$at: $key must be ".$this->either($values).', got '.$this->show($value);
        }
    }

    /**
     * @param  list<string>  $values
     */
    private function either(array $values): string
    {
        $last = array_pop($values);

        return implode(', ', $values).' or '.$last;
    }

    private function checkCompetitionKey(string $at, mixed $value): void
    {
        $this->checkOneOf($at, 'competition', $value, Competitions::keys());
    }

    private function checkSeason(string $at, mixed $value): void
    {
        try {
            Season::years(is_string($value) ? $value : '');
        } catch (InvalidArgumentException) {
            $this->errors[] = "$at: season must be YYYY or YYYY-YY (the second year follows the first), got ".$this->show($value);
        }
    }

    /**
     * The ref and the retrieval date of a fact.
     *
     * @param  array<string, mixed>  $line
     */
    private function checkProvenance(string $at, array $line): void
    {
        $this->checkText($at, 'ref', $line['ref'], 255);
        $this->checkRetrieved($at, '', $line['retrieved']);
    }

    /** A ref no other line of the file has. */
    private function uniqueRef(string $file, string $at, mixed $ref): void
    {
        if (! is_string($ref) || $ref === '') {
            return;
        }
        if (isset($this->seen["ref|$file|$ref"])) {
            $this->errors[] = "$at: duplicate ref \"$ref\"";
        }
        $this->seen["ref|$file|$ref"] = 1;
    }

    /** Whether a QID is in clubs.jsonl or national_teams.jsonl. */
    private function isTeam(mixed $qid): bool
    {
        return is_string($qid) && in_array($this->fileOf[$qid] ?? null, ['clubs', 'national_teams'], true);
    }

    /** A [home, away] pair of whole numbers from 0 to COUNT_MAX. */
    private function isPair(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) !== 2) {
            return false;
        }
        foreach ($value as $count) {
            if (! is_int($count) || $count < 0 || $count > self::COUNT_MAX) {
                return false;
            }
        }

        return true;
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
        $this->checkText($at, 'city', $value, 100, true);
    }

    /** Text of 1 to $max characters (or null when $nullable). */
    private function checkText(string $at, string $key, mixed $value, int $max, bool $nullable = false): void
    {
        if ($value === null && $nullable) {
            return;
        }
        if (! $this->isText($value, $max)) {
            $this->errors[] = "$at: $key must be text of 1 to $max characters".($nullable ? ' or null' : '');
        }
    }

    /** The sitelink count of an entity line: every line has one (0 for none), null is refused too. */
    private function checkSitelinks(string $at, mixed $value): void
    {
        if (! is_int($value) || $value < 0 || $value > self::COUNT_MAX) {
            $this->errors[] = "$at: sitelinks must be a whole number from 0 to ".self::COUNT_MAX.', got '.$this->show($value);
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

    /** A full day: YYYY-MM-DD, a real date. */
    private function isDay(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function checkDay(string $at, string $key, mixed $value): void
    {
        if (! $this->isDay($value)) {
            $this->errors[] = "$at: $key must be a YYYY-MM-DD date, got ".$this->show($value);
        }
    }

    /** The retrieval date of a fact; $prefix is the name of the nested fact ("spell 1 ") or empty. */
    private function checkRetrieved(string $at, string $prefix, mixed $value): void
    {
        if (! $this->isDay($value)) {
            $this->errors[] = "$at: {$prefix}retrieved must be a YYYY-MM-DD date, got ".$this->show($value);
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
