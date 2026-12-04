<?php

namespace App\Catalogue;

use App\Catalogue\Checks\ReferenceChecks;
use App\Catalogue\Fetch\Competitions;
use App\Content\SyncReport;
use App\Enums\AliasType;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\SpellRole;
use App\Models\CatalogueFingerprint;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Competition;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\FootballMatch;
use App\Models\Goal;
use App\Models\Honour;
use App\Models\Nation;
use App\Models\NationalTeam;
use App\Models\Person;
use App\Models\Shootout;
use App\Models\Spell;
use App\Models\Squad;
use App\Models\Stadium;
use App\Models\TeamName;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Brings the database in line with a valid catalogue snapshot, idempotently, in one transaction (a dry run rolls it
 * back), run again from the start after a deadlock (ATTEMPTS). Entities are matched by QID only, in the order
 * nations, stadiums, clubs with their home stadiums, national teams, competitions, editions, people with their player
 * spells; then team names, the teams, squads and winners of the editions, and matches with their goals and shootouts.
 * Everything stored is read first, in chunks, and compared here: the writer is called only for what differs, so a
 * second run sends no write.
 *
 * Entities of the content pack keep their pack name and aliases; the others take the snapshot name, with no other
 * alias. An edition is named "<season> <competition name>" (the pack's name of a pack competition) and adopts a stored
 * edition of that name without a QID. Entities that left the snapshot are never deleted, and the spells of people
 * absent from it, like every coach spell, are never touched. All writes go through EntityWriter.
 *
 * Every fact carries its source, ref, retrieval date and confirmation (App\Enums\Confirmation):
 * - Spells, editions, edition teams from Wikidata and team names are `single` from Wikidata; a team name that
 *   Wikidata and martj42 both give with the same range is `confirmed`.
 * - International matches, goals and shootouts: Reconciler::internationals() pairs openfootball (World Cup, Euro)
 *   with martj42; a pair that agrees is `confirmed` with both refs in source_ref and second_source_ref, a pair that
 *   disagrees `conflicting` (written with the primary source's values: openfootball for a pair, martj42 for other
 *   internationals), everything else `single`. League and Champions League matches are `single` openfootball.
 *   home_score/away_score are the score after extra time when there was one (openfootball's `et`, else `score`).
 *   martj42 gives tournament, city, country and neutral to a paired match.
 * - Season winners (honours): Reconciler::winners() pairs Wikidata's winner with the winner openfootball gives: the
 *   winner of a league season is the team first in its table, ranked by points, goal difference, then goals scored
 *   (only when the table is complete: every team played 2 * (teams - 1) matches, and no other team is level with the
 *   first on all three; point deductions are not applied); of any other competition, the winner
 *   of the one match with round "Final" (score after extra time, else the shootout). An openfootball winner of an
 *   edition that is not in editions.jsonl is not written.
 * - Edition teams: a team is in an edition when Wikidata lists it (P1923), plays one of its openfootball matches
 *   or is in its openfootball squads (`confirmed` when Wikidata and openfootball both have it). A complete league
 *   season gives the table (played to points) and the position, which is left empty for teams level on points, goal
 *   difference and goals scored.
 *
 * The snapshot is streamed: people, clubs and the match files are read from disk in chunks (CatalogueSnapshot::chunks()),
 * never as a whole, and the matches are reconciled and written one year at a time (FactIndex). What a whole run holds
 * is the QID => id map of the entities, the league tables' input and the small files.
 *
 * A real run (not a dry run) records the SyncFingerprint of what it read in catalogue_fingerprints, in the same
 * transaction as its writes, unless it is the newest one already (a forced run on an unchanged database writes
 * nothing); recorded() is the newest one.
 *
 * A section whose files are not in the snapshot is not touched (an older snapshot syncs as before); one whose files
 * are there but empty is emptied. A match that is not in the snapshot any more is deleted with its goals and
 * shootout, but only a match one of whose sources has its files in the snapshot (an openfootball-only snapshot leaves
 * the martj42 matches, goals and shootouts alone, and the other way round).
 *
 * Constraint: run() takes the framework's transactions manager away from the connection for its whole run (see the
 * comment there; nested transactions would make it quadratic). So nothing inside the sync may register an
 * after-commit callback (DB::afterCommit(), a ShouldDispatchAfterCommit event, a queued job or listener with
 * afterCommit, a ShouldBroadcast event): it would run at once or be lost. The sync dispatches none, the models it writes
 * have no observers that do, and CatalogueSyncSkipTest keeps it that way. A change that needs one must read the
 * sync's result and dispatch after run() returns.
 *
 * @phpstan-import-type Fact from Reconciler
 */
class CatalogueSync
{
    public const array SECTIONS = [
        'nations', 'stadiums', 'clubs', 'national_teams', 'competitions', 'editions', 'people', 'spells', 'club_stadiums',
        'team_names', 'edition_teams', 'squads', 'honours', 'matches', 'goals', 'shootouts',
    ];

    /** Attempts of the sync transaction (see ContentSync::ATTEMPTS). */
    private const int ATTEMPTS = 3;

    /** Lines read from the database per query. */
    private const int CHUNK = 1000;

    /** The matches of the whole World Cup 2022: when a snapshot has them all, the 2022 check runs. */
    private const int WORLD_CUP_2022_MATCHES = 64;

    /** @var array<string, int> entity id by QID of every snapshot entity synced so far */
    private array $ids = [];

    /** @var array<string, EntityKind> the kind of every club and national team of the snapshot, by QID */
    private array $kinds = [];

    /** @var array<string, int> the entity id of every edition of the snapshot by "competition QID|season" */
    private array $editionIds = [];

    /** @var array<string, array{confirmed: int, single: int, conflicting: int}> */
    private array $confirmations = [];

    /** @var list<string> */
    private array $checkLines = [];

    /** @var array<string, int> the openfootball matches written without an edition, by "competition season" */
    private array $withoutEdition = [];

    public function __construct(private readonly EntityWriter $writer, private readonly Reconciler $reconciler = new Reconciler) {}

    /** The fingerprint the newest real sync recorded, null when none ran. */
    public static function recorded(): ?string
    {
        $fingerprint = CatalogueFingerprint::query()->orderByDesc('id')->value('fingerprint');

        return is_string($fingerprint) ? $fingerprint : null;
    }

    /**
     * The fingerprint of the snapshot in $snapshotDir (with the content pack entities and the sync code) when it is
     * the recorded one, so a sync would find nothing to do and callers skip it; null when it differs or none ran.
     */
    public static function unchanged(string $snapshotDir): ?string
    {
        $recorded = self::recorded();
        $fingerprint = $recorded === null ? null : SyncFingerprint::of($snapshotDir);

        return $fingerprint === $recorded ? $fingerprint : null;
    }

    /**
     * What the last run found per kind of fact (matches, goals, shootouts, honours that the snapshot has): how many
     * the sources confirm, only one gives, or disagree on.
     *
     * @return array<string, array{confirmed: int, single: int, conflicting: int}>
     */
    public function confirmations(): array
    {
        return $this->confirmations;
    }

    /**
     * The lines of the reference checks of the last run: the World Cup 2022 check, when the snapshot has the whole
     * tournament. A report only; the fetch is what refuses a snapshot that fails it.
     *
     * @return list<string>
     */
    public function checkLines(): array
    {
        return $this->checkLines;
    }

    /**
     * Runs CatalogueSnapshot::checkDatabase() on the snapshot first (nothing again when the caller already did).
     * A run that is not a dry run records the fingerprint of the snapshot, content pack entities and sync code when
     * it is not the recorded one.
     *
     * @throws InvalidArgumentException when the snapshot (or the content pack) has errors
     */
    public function run(CatalogueSnapshot $snapshot, bool $dryRun = false): SyncReport
    {
        $snapshot->checkDatabase();
        if ($snapshot->errors() !== []) {
            throw new InvalidArgumentException("The catalogue snapshot has errors:\n".implode("\n", $snapshot->errors()));
        }
        $packNames = $snapshot->packNames();
        $fingerprint = $dryRun ? null : SyncFingerprint::of($snapshot->path());

        // As in ContentSync: a dry run throws this sentinel at the end of the transaction to roll it back.
        $dryRunRollback = new LogicException('Catalogue sync dry run: roll back');
        $report = null;

        // Every EntityWriter call is a nested DB::transaction (a savepoint). The framework's transactions manager keeps
        // a record of each one until the outermost commit and copies its list on every nested commit, so a sync of
        // half a million writer calls in one transaction slows down quadratically: measured 0.1 ms per nested
        // transaction for the first 5,000 and 3.8 ms for the 40,000th, and 56 minutes (3,351 s) for a full dry run. Nothing here
        // registers an after-commit callback, so the manager is left out for the run and put back after it. Only when
        // the sync opens the outermost transaction: a caller's open transaction (a test, an outer DB::transaction) has
        // its records and after-commit callbacks in the manager, so then the sync runs with it, slower.
        $connection = DB::connection();
        $manager = app('db.transactions');
        $withoutManager = $connection->transactionLevel() === 0;
        if ($withoutManager) {
            $connection->unsetTransactionManager();
        }
        try {
            return DB::transaction(function () use ($snapshot, $packNames, $dryRun, $fingerprint, $dryRunRollback, &$report): SyncReport {
                $report = new SyncReport(self::SECTIONS);
                $this->ids = [];
                $this->kinds = [];
                $this->editionIds = [];
                $this->confirmations = [];
                $this->checkLines = [];
                $this->withoutEdition = [];

                $nations = $snapshot->lines('nations');
                $cleared = $this->releaseFifaCodes($nations);
                $this->entities(EntityKind::Nation, 'nations', $nations, $packNames, $report,
                    fn (array $line) => ['fifa_code' => $line['fifa_code'], 'confederation' => $line['confederation']], $cleared);
                // A nation that lost its code and is not in the snapshot any more.
                $report->add('nations', SyncReport::UPDATED, count(array_diff_key($cleared, array_flip($this->ids))));

                $this->entities(EntityKind::Stadium, 'stadiums', $snapshot->lines('stadiums'), $packNames, $report,
                    fn (array $line) => [
                        'nation_id' => $this->idOf($line['nation']), 'city' => $line['city'],
                        'capacity' => $line['capacity'], 'opened_year' => $line['opened_year'],
                    ]);

                $this->entities(EntityKind::Club, 'clubs', $snapshot->stream('clubs'), $packNames, $report,
                    fn (array $line) => ['nation_id' => $this->idOf($line['nation']), 'city' => $line['city'], 'founded_year' => $line['founded_year']]);
                foreach ($snapshot->stream('clubs') as $line) {
                    $this->kinds[$line['qid']] = EntityKind::Club;
                }
                $this->clubStadiums($snapshot, $report);

                $nationalTeams = $snapshot->lines('national_teams');
                $this->entities(EntityKind::NationalTeam, 'national_teams', $nationalTeams, $packNames, $report,
                    fn (array $line) => ['nation_id' => $this->idOf($line['nation']), 'gender' => $line['gender']]);
                foreach ($nationalTeams as $line) {
                    $this->kinds[$line['qid']] = EntityKind::NationalTeam;
                }

                $competitions = $snapshot->lines('competitions');
                $this->entities(EntityKind::Competition, 'competitions', $competitions, $packNames, $report,
                    fn (array $line) => ['type' => $line['type'], 'nation_id' => $this->idOf($line['nation'])]);

                $editions = $this->editions($snapshot, $packNames, $report);

                $this->people($snapshot, $packNames, $report);

                $this->teamNames($snapshot, $report);
                $this->facts($snapshot, $editions, $report);

                if ($fingerprint !== null && $fingerprint !== self::recorded()) {
                    CatalogueFingerprint::query()->create(['fingerprint' => $fingerprint]);
                }
                if ($dryRun) {
                    throw $dryRunRollback;
                }

                return $report;
            }, self::ATTEMPTS);
        } catch (LogicException $e) {
            if ($e !== $dryRunRollback || $report === null) {
                throw $e;
            }

            return $report;
        } finally {
            if ($withoutManager) {
                $connection->setTransactionManager($manager);
            }
        }
    }

    private static function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    /**
     * fifa_code is unique: a code the snapshot gives to another nation than the one holding it is first cleared
     * on its holder, also when the holder is not in the snapshot any more.
     *
     * @param  list<array<string, mixed>>  $nations
     * @return array<int, true> the entity ids of the nations whose code was cleared
     */
    private function releaseFifaCodes(array $nations): array
    {
        $wanted = [];
        foreach ($nations as $line) {
            if (is_string($line['fifa_code'])) {
                $wanted[$line['fifa_code']] = $line['qid'];
            }
        }
        if ($wanted === []) {
            return [];
        }

        $holders = Nation::query()->whereNotNull('fifa_code')->pluck('entity_id', 'fifa_code')->all();
        $ids = [];
        foreach (array_chunk(array_values($wanted), self::CHUNK) as $qids) {
            $ids += Entity::query()->whereIn('wikidata_qid', $qids)->pluck('id', 'wikidata_qid')->all();
        }
        $cleared = [];
        foreach ($wanted as $code => $qid) {
            $holder = $holders[$code] ?? null;
            if ($holder !== null && (int) $holder !== ($ids[$qid] ?? null)) {
                $this->writer->clearFifaCode((int) $holder);
                $cleared[(int) $holder] = true;
            }
        }

        return $cleared;
    }

    /**
     * Creates or updates the entities of one file: the child columns $wanted gives for a line are compared with
     * the stored ones (stored(): same keys, same formats), the line's sitelinks with the entity's, and the name of an
     * entity the pack does not own with the line's name. An entity in $written was already written in this sync
     * (releaseFifaCodes()) and counts as updated even when it is in line now. The lines are read CHUNK at a time.
     *
     * @param  iterable<array<string, mixed>>  $lines
     * @param  array<string, string>  $packNames
     * @param  Closure(array<string, mixed>): array<string, mixed>  $wanted
     * @param  array<int, true>  $written
     */
    private function entities(EntityKind $kind, string $section, iterable $lines, array $packNames, SyncReport $report, Closure $wanted, array $written = []): void
    {
        foreach (JsonLines::chunks($lines, self::CHUNK) as $chunk) {
            $this->entityChunk($kind, $section, $chunk, $packNames, $report, $wanted, $written);
        }
    }

    /**
     * One chunk of entities(): the stored entities and child rows are read in two queries.
     *
     * @param  list<array<string, mixed>>  $chunk
     * @param  array<string, string>  $packNames
     * @param  Closure(array<string, mixed>): array<string, mixed>  $wanted
     * @param  array<int, true>  $written
     */
    private function entityChunk(EntityKind $kind, string $section, array $chunk, array $packNames, SyncReport $report, Closure $wanted, array $written = []): void
    {
        $childClass = match ($kind) {
            EntityKind::Nation => Nation::class,
            EntityKind::Stadium => Stadium::class,
            EntityKind::Club => Club::class,
            EntityKind::NationalTeam => NationalTeam::class,
            EntityKind::Competition => Competition::class,
            EntityKind::Edition => Edition::class,
            default => Person::class,
        };

        $entities = Entity::query()->whereIn('wikidata_qid', array_column($chunk, 'qid'))->get(['id', 'kind', 'name', 'wikidata_qid', 'sitelinks'])
            ->keyBy('wikidata_qid');
        $children = $childClass::query()->whereIn('entity_id', $entities->pluck('id')->all())->get()->keyBy('entity_id');

        foreach ($chunk as $line) {
            $qid = $line['qid'];
            $attributes = $wanted($line);
            $packName = $packNames[$qid] ?? null;
            $entity = $entities->get($qid);

            if ($entity === null) {
                // A stored edition of that name without a QID is adopted by write(): an update, not a new row.
                $adopted = $kind === EntityKind::Edition
                    && Entity::query()->where('kind', $kind)->where('name', $packName ?? $line['name'])->whereNull('wikidata_qid')->exists();
                $entity = $this->write($kind, $qid, $packName ?? $line['name'], $attributes, $packName !== null, $line['sitelinks']);
                $report->add($section, $adopted ? SyncReport::UPDATED : SyncReport::CREATED);
            } else {
                $child = $children->get($entity->id);
                $renamed = $packName === null && $entity->name !== $line['name'];
                if ($renamed || $child === null || $this->stored($child) !== $attributes || $entity->sitelinks !== $line['sitelinks']) {
                    $this->write($kind, $qid, $packName ?? $line['name'], $attributes, $packName !== null, $line['sitelinks']);
                    $report->add($section, SyncReport::UPDATED);
                } else {
                    $report->add($section, isset($written[$entity->id]) ? SyncReport::UPDATED : SyncReport::UNCHANGED);
                }
            }
            $this->ids[$qid] = $entity->id;
        }
    }

    /**
     * The people and, in the same pass over the file, each chunk's player spells.
     *
     * @param  array<string, string>  $packNames
     */
    private function people(CatalogueSnapshot $snapshot, array $packNames, SyncReport $report): void
    {
        foreach ($snapshot->chunks('people') as $chunk) {
            $this->entityChunk(EntityKind::Person, 'people', $chunk, $packNames, $report, function (array $line): array {
                $born = CatalogueSnapshot::date($line['born']);

                return [
                    'born_on' => $born['on'], 'born_year' => $born['year'], 'born_month' => $born['month'],
                    'born_precision' => $born['precision']?->value,
                    'nation_id' => $this->idOf($line['nation']),
                    'position' => $line['position'],
                ];
            });
            $this->spells($chunk, $report);
        }
    }

    private function clubStadiums(CatalogueSnapshot $snapshot, SyncReport $report): void
    {
        foreach ($snapshot->chunks('clubs') as $chunk) {
            $stored = [];
            $ids = array_map(fn (array $line) => $this->ids[$line['qid']], $chunk);
            foreach (ClubStadium::query()->whereIn('club_id', $ids)->get() as $row) {
                $stored[$row->club_id][] = EntityWriter::clubStadiumKey(EntityWriter::clubStadiumRow($row));
            }

            foreach ($chunk as $line) {
                $clubId = $this->ids[$line['qid']];
                $rows = array_map(fn (array $row) => [
                    'stadium_id' => $this->ids[$row['stadium']], 'from_year' => $row['from_year'], 'to_year' => $row['to_year'],
                ], $line['stadiums']);
                $this->replace($report, 'club_stadiums', $stored[$clubId] ?? [], array_map(EntityWriter::clubStadiumKey(...), $rows),
                    fn () => $this->writer->replaceClubStadiums($clubId, $rows));
            }
        }
    }

    /**
     * The player spells of one chunk of people.
     *
     * @param  list<array<string, mixed>>  $people
     */
    private function spells(array $people, SyncReport $report): void
    {
        $stored = [];
        $ids = array_map(fn (array $line) => $this->ids[$line['qid']], $people);
        foreach (Spell::query()->whereIn('person_id', $ids)->where('role', SpellRole::Player)->get() as $spell) {
            $stored[$spell->person_id][] = EntityWriter::spellKey(EntityWriter::spellRow($spell));
        }

        foreach ($people as $line) {
            $personId = $this->ids[$line['qid']];
            $rows = array_map(function (array $spell): array {
                $start = CatalogueSnapshot::date($spell['start']);
                $end = CatalogueSnapshot::date($spell['end']);

                return [
                    'team_id' => $this->ids[$spell['team']], 'team_kind' => $this->kinds[$spell['team']],
                    'started_on' => $start['on'], 'ended_on' => $end['on'], 'started_year' => $start['year'], 'ended_year' => $end['year'],
                    'started_month' => $start['month'], 'started_precision' => $start['precision'],
                    'ended_month' => $end['month'], 'ended_precision' => $end['precision'],
                    'is_loan' => $spell['loan'], 'league_apps' => $spell['league_apps'], 'league_goals' => $spell['league_goals'],
                    ...$this->provenance(FactSource::Wikidata, $spell['ref'], $spell['retrieved']),
                ];
            }, $line['spells']);
            $this->replace($report, 'spells', $stored[$personId] ?? [], array_map(EntityWriter::spellKey(...), $rows),
                fn () => $this->writer->replaceSpells($personId, $rows));
        }
    }

    /**
     * Compares the stored rows of one owner with the wanted ones as multisets of keys and calls $replace only
     * when they differ.
     *
     * @param  list<string>  $stored
     * @param  list<string>  $wanted
     * @param  Closure(): array{created: int, deleted: int, updated?: int}  $replace
     */
    private function replace(SyncReport $report, string $section, array $stored, array $wanted, Closure $replace): void
    {
        sort($stored);
        sort($wanted);
        if ($stored === $wanted) {
            $report->add($section, SyncReport::UNCHANGED, count($wanted));

            return;
        }

        $result = $replace();
        $updated = $result['updated'] ?? 0;
        $report->add($section, SyncReport::CREATED, $result['created']);
        $report->add($section, SyncReport::UPDATED, $updated);
        $report->add($section, SyncReport::DELETED, $result['deleted']);
        $report->add($section, SyncReport::UNCHANGED, count($wanted) - $result['created'] - $updated);
    }

    /**
     * The child columns entities() compares, as stored, in the format and key order its $wanted closures give.
     *
     * @return array<string, mixed>
     */
    private function stored(Model $child): array
    {
        return match (true) {
            $child instanceof Nation => ['fifa_code' => $child->fifa_code, 'confederation' => $child->confederation?->value],
            $child instanceof Stadium => [
                'nation_id' => self::int($child->nation_id), 'city' => $child->city,
                'capacity' => self::int($child->capacity), 'opened_year' => self::int($child->opened_year),
            ],
            $child instanceof Club => ['nation_id' => self::int($child->nation_id), 'city' => $child->city, 'founded_year' => self::int($child->founded_year)],
            $child instanceof NationalTeam => ['nation_id' => self::int($child->nation_id), 'gender' => $child->gender->value],
            $child instanceof Competition => ['type' => $child->type->value, 'nation_id' => self::int($child->nation_id)],
            $child instanceof Edition => [
                'competition_id' => self::int($child->competition_id), 'season' => $child->season,
                'started_on' => $child->started_on?->format('Y-m-d'), 'started_year' => $child->started_year, 'started_month' => $child->started_month,
                'started_precision' => $child->started_precision?->value,
                'ended_on' => $child->ended_on?->format('Y-m-d'), 'ended_year' => $child->ended_year, 'ended_month' => $child->ended_month,
                'ended_precision' => $child->ended_precision?->value,
                'source' => $child->source?->value, 'source_ref' => $child->source_ref,
                'retrieved_at' => $child->retrieved_at?->format('Y-m-d'), 'confirmation' => $child->confirmation?->value,
            ],
            $child instanceof Person => [
                'born_on' => $child->born_on?->format('Y-m-d'), 'born_year' => $child->born_year, 'born_month' => $child->born_month,
                'born_precision' => $child->born_precision?->value,
                'nation_id' => self::int($child->nation_id),
                'position' => $child->position?->value,
            ],
            default => throw new LogicException('No catalogue columns for '.$child::class),
        };
    }

    /**
     * Creates or updates one entity. An edition without a QID in the database is first looked up by its name (an
     * edition written before it had one), so it gets the QID instead of a second row.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function write(EntityKind $kind, string $qid, string $name, array $attributes, bool $keepName, int $sitelinks): Entity
    {
        if ($kind === EntityKind::Edition && ! Entity::query()->where('wikidata_qid', $qid)->exists()) {
            // The stored edition adopted by name keeps the aliases it has (syncByQid() deletes the ones not given).
            $stored = Entity::query()->where('kind', $kind)->where('name', $name)->whereNull('wikidata_qid')->orderBy('id')->first();
            $aliases = $stored === null ? [] : $stored->aliases()->where('type', '!=', AliasType::Name)->orderBy('id')->get()
                ->map(fn (EntityAlias $alias) => ['alias' => $alias->alias, 'type' => $alias->type])->all();

            // syncByQid() gives the stored edition its QID; syncCatalogue() then finds it and writes the sitelinks.
            $this->writer->syncByQid($kind, $qid, $name, $aliases, $attributes);
        }

        return $this->writer->syncCatalogue($kind, $qid, $name, $attributes, $keepName, $sitelinks);
    }

    /**
     * The provenance columns of a row.
     *
     * @return array{source: FactSource, source_ref: string, retrieved_at: string, second_source: ?FactSource, second_source_ref: ?string, second_retrieved_at: ?string, confirmation: Confirmation}
     */
    private function provenance(
        FactSource $source, string $ref, string $retrieved, ?FactSource $second = null, ?string $secondRef = null,
        ?string $secondRetrieved = null, Confirmation $confirmation = Confirmation::Single,
    ): array {
        return [
            'source' => $source, 'source_ref' => $ref, 'retrieved_at' => $retrieved,
            'second_source' => $second, 'second_source_ref' => $secondRef, 'second_retrieved_at' => $secondRetrieved,
            'confirmation' => $confirmation,
        ];
    }

    /**
     * The provenance of a Reconciler fact: its primary source and ref, and the second ones when two sources gave it.
     *
     * @param  Fact  $fact
     * @return array{source: FactSource, source_ref: string, retrieved_at: string, second_source: ?FactSource, second_source_ref: ?string, second_retrieved_at: ?string, confirmation: Confirmation}
     */
    private function factProvenance(array $fact, string $retrieved, ?string $secondRetrieved): array
    {
        $two = isset($fact['sources'][1]);

        return $this->provenance(
            FactSource::from($fact['sources'][0]), $fact['refs'][0], $retrieved,
            $two ? FactSource::from($fact['sources'][1]) : null, $two ? $fact['refs'][1] : null, $two ? $secondRetrieved : null,
            Confirmation::from($fact['confirmation']),
        );
    }

    /**
     * Syncs the editions: named "<season> <competition name>", with their dates at their precision and the
     * Wikidata provenance. Returns the lines (with the name) for the winners, teams and squads.
     *
     * @param  array<string, string>  $packNames
     * @return list<array<string, mixed>>
     */
    private function editions(CatalogueSnapshot $snapshot, array $packNames, SyncReport $report): array
    {
        $names = [];
        foreach ($snapshot->lines('competitions') as $line) {
            $names[$line['qid']] = $packNames[$line['qid']] ?? $line['name'];
        }
        $lines = array_map(fn (array $line) => [...$line, 'name' => "{$line['season']} ".($names[$line['competition']] ?? '')], $snapshot->lines('editions'));

        $this->entities(EntityKind::Edition, 'editions', $lines, $packNames, $report, function (array $line): array {
            $start = CatalogueSnapshot::date($line['start']);
            $end = CatalogueSnapshot::date($line['end']);

            return [
                'competition_id' => $this->idOf($line['competition']), 'season' => $line['season'],
                'started_on' => $start['on'], 'started_year' => $start['year'], 'started_month' => $start['month'],
                'started_precision' => $start['precision']?->value,
                'ended_on' => $end['on'], 'ended_year' => $end['year'], 'ended_month' => $end['month'],
                'ended_precision' => $end['precision']?->value,
                'source' => FactSource::Wikidata->value, 'source_ref' => $line['ref'], 'retrieved_at' => $line['retrieved'],
                'confirmation' => Confirmation::Single->value,
            ];
        });
        foreach ($lines as $line) {
            $this->editionIds["{$line['competition']}|{$line['season']}"] = $this->ids[$line['qid']];
        }

        return $lines;
    }

    /**
     * Team names: Wikidata's and martj42's, a name both give with the same range once, `confirmed`. Every team that
     * has names in the database or in the snapshot is made exactly its wanted names.
     */
    private function teamNames(CatalogueSnapshot $snapshot, SyncReport $report): void
    {
        if (! $snapshot->has('team_names') && ! $snapshot->has('martj42/team_names')) {
            return;
        }

        $wikidata = $this->namesByTeam($snapshot->lines('team_names'));
        $martj42 = $this->namesByTeam($snapshot->lines('martj42/team_names'));

        $wanted = [];
        $kindOf = [];
        foreach (array_unique([...array_keys($wikidata), ...array_keys($martj42)]) as $team) {
            $id = $this->ids[$team];
            $kindOf[$id] = $this->kinds[$team];
            foreach (array_unique([...array_keys($wikidata[$team] ?? []), ...array_keys($martj42[$team] ?? [])]) as $key) {
                $first = $wikidata[$team][$key] ?? null;
                $second = $martj42[$team][$key] ?? null;
                $line = $first ?? $second;
                $from = CatalogueSnapshot::date($line['from']);
                $to = CatalogueSnapshot::date($line['to']);
                $wanted[$id][] = [
                    'name' => $line['name'],
                    'valid_from_on' => $from['on'], 'valid_from_year' => $from['year'], 'valid_from_month' => $from['month'], 'valid_from_precision' => $from['precision'],
                    'valid_to_on' => $to['on'], 'valid_to_year' => $to['year'], 'valid_to_month' => $to['month'], 'valid_to_precision' => $to['precision'],
                    ...($first !== null && $second !== null
                        ? $this->provenance(FactSource::Wikidata, $first['ref'], $first['retrieved'], FactSource::Martj42, $second['ref'], $second['retrieved'], Confirmation::Confirmed)
                        : $this->provenance($first !== null ? FactSource::Wikidata : FactSource::Martj42, $line['ref'], $line['retrieved'])),
                ];
            }
        }

        $owners = array_values(array_unique([...array_keys($wanted), ...array_map(intval(...), TeamName::query()->distinct()->pluck('team_id')->all())]));
        $this->perOwner($report, 'team_names', TeamName::class, 'team_id', $owners, $wanted,
            fn (Model $name) => $name instanceof TeamName ? EntityWriter::teamNameKey(EntityWriter::teamNameRow($name)) : '',
            EntityWriter::teamNameKey(...),
            fn (int $id, array $rows) => $this->writer->replaceTeamNames($id, $kindOf[$id] ?? EntityKind::Club, $rows));
    }

    /**
     * The team name lines by team QID and "name|from|to".
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function namesByTeam(array $lines): array
    {
        $names = [];
        foreach ($lines as $line) {
            $names[$line['team']]["{$line['name']}|{$line['from']}|{$line['to']}"] ??= $line;
        }

        return $names;
    }

    /**
     * Makes the rows of every owner (a team, an edition, a match) in $model exactly the wanted ones: the stored rows
     * of $ownerIds are read in chunks and compared as multisets of keys, the writer is called only for an owner
     * that differs.
     *
     * @param  class-string<Model>  $model
     * @param  list<int>  $ownerIds
     * @param  array<int, list<array<string, mixed>>>  $wanted  rows by owner id
     * @param  Closure(Model): string  $storedKey
     * @param  Closure(array<string, mixed>): string  $wantedKey
     * @param  Closure(int, list<array<string, mixed>>): array{created: int, deleted: int, updated?: int}  $replace
     */
    private function perOwner(SyncReport $report, string $section, string $model, string $column, array $ownerIds, array $wanted, Closure $storedKey, Closure $wantedKey, Closure $replace): void
    {
        foreach (array_chunk($ownerIds, self::CHUNK) as $chunk) {
            $stored = [];
            foreach ($model::query()->whereIn($column, $chunk)->get() as $row) {
                $stored[(int) $row->getAttribute($column)][] = $storedKey($row);
            }
            foreach ($chunk as $id) {
                $rows = $wanted[$id] ?? [];
                $this->replace($report, $section, $stored[$id] ?? [], array_map($wantedKey, $rows), fn () => $replace($id, $rows));
            }
        }
    }

    /**
     * Edition teams, squads, winners, then matches with their goals and shootouts, from the facts of the sources.
     *
     * @param  list<array<string, mixed>>  $editions  editions.jsonl lines
     */
    private function facts(CatalogueSnapshot $snapshot, array $editions, SyncReport $report): void
    {
        $index = FactIndex::build($snapshot);
        $tables = $this->leagueTables($index);

        if ($snapshot->has('editions')) {
            $this->editionTeams($editions, $index, $snapshot, $tables, $report);
        }
        if ($snapshot->has('openfootball/squads')) {
            $this->squads($snapshot, $report);
        }
        if ($snapshot->has('openfootball/matches') || $snapshot->has('martj42/matches')) {
            $this->matches($snapshot, $index, $report);
        }
        if ($snapshot->has('editions')) {
            $this->honours($editions, $index, $tables, $report);
        }
    }

    /**
     * The final table of every complete league season of the openfootball matches, by "competition QID|season": each
     * team's stats and position (null for a team that the tie-break does not separate from the team above or below
     * it), the winner (null when the first team is level on points with the second and the tie-break does not
     * separate them: no winner is written then) and the file the table came from. A season is complete when every team played
     * 2 * (teams - 1) matches. The league's own tie-break ranks teams level on points (ReferenceChecks::tieBreakOf():
     * head-to-head first in La Liga and Serie A, goal difference first elsewhere); a Serie A points tie for first or
     * 17th place from 2022-23 is decided by a play-off match that is not in the data, so those teams have no position
     * and the title no winner. Point deductions are not in the data.
     *
     * @return array<string, array{teams: array<string, array<string, int|null>>, winner: ?string, ref: string, retrieved: string}>
     */
    private function leagueTables(FactIndex $index): array
    {
        $tables = [];
        foreach ($index->leagues() as $key => $league) {
            [$qid, $season] = explode('|', $key, 2);
            $competition = Competitions::keyOf($qid) ?? '';
            $playOffs = $competition === 'serie_a' && (int) mb_substr($season, 0, 4) >= 2022 ? [1, 17] : [];
            $table = ReferenceChecks::leagueStandings($league['rows'], ReferenceChecks::tieBreakOf($competition), $playOffs);
            $count = count($table);
            if ($count < 2) {
                continue;
            }
            foreach ($table as $row) {
                if ($row['played'] !== 2 * ($count - 1)) {
                    continue 2;
                }
            }

            $teams = [];
            foreach ($table as $position => $row) {
                $teams[$row['team']] = [
                    'position' => $row['tied'] ? null : $position + 1, 'played' => $row['played'], 'won' => $row['won'],
                    'drawn' => $row['drawn'], 'lost' => $row['lost'], 'goals_for' => $row['goals_for'],
                    'goals_against' => $row['goals_against'], 'points' => $row['points'],
                ];
            }
            $tables[$key] = [
                'teams' => $teams,
                'winner' => $table[0]['tied'] ? null : $table[0]['team'],
                'ref' => $league['ref'],
                'retrieved' => $league['retrieved'],
            ];
        }

        return $tables;
    }

    /**
     * @param  list<array<string, mixed>>  $editions
     * @param  array<string, array{teams: array<string, array<string, int|null>>, winner: ?string, ref: string, retrieved: string}>  $tables
     */
    private function editionTeams(array $editions, FactIndex $index, CatalogueSnapshot $snapshot, array $tables, SyncReport $report): void
    {
        // Edition => team => ref and retrieved of the first openfootball match, else the first squad line.
        $openfootball = $index->teams();
        foreach ($snapshot->stream('openfootball/squads') as $squad) {
            $key = Competitions::qidOf($squad['competition']).'|'.$squad['season'];
            $openfootball[$key][$squad['team']] ??= [$squad['ref'], $squad['retrieved']];
        }

        $wanted = [];
        $owners = [];
        foreach ($editions as $edition) {
            $key = "{$edition['competition']}|{$edition['season']}";
            $id = $this->ids[$edition['qid']];
            $owners[] = $id;
            $wikidata = [];
            foreach ($edition['teams'] as $team) {
                $wikidata[$team['team']] ??= $team['ref'];
            }
            foreach (array_unique([...array_keys($wikidata), ...array_keys($openfootball[$key] ?? [])]) as $team) {
                $in = $openfootball[$key][$team] ?? null;
                $stats = $tables[$key]['teams'][$team] ?? [];
                $wanted[$id][] = [
                    'team_id' => $this->ids[$team], 'team_kind' => $this->kinds[$team], 'position' => $stats['position'] ?? null, 'stage' => null,
                    'played' => $stats['played'] ?? null, 'won' => $stats['won'] ?? null, 'drawn' => $stats['drawn'] ?? null,
                    'lost' => $stats['lost'] ?? null, 'goals_for' => $stats['goals_for'] ?? null, 'goals_against' => $stats['goals_against'] ?? null,
                    'points' => $stats['points'] ?? null,
                    ...(isset($wikidata[$team]) && $in !== null
                        ? $this->provenance(FactSource::Wikidata, $wikidata[$team], $edition['retrieved'], FactSource::Openfootball, $in[0], $in[1], Confirmation::Confirmed)
                        : (isset($wikidata[$team])
                            ? $this->provenance(FactSource::Wikidata, $wikidata[$team], $edition['retrieved'])
                            : $this->provenance(FactSource::Openfootball, $in[0] ?? '', $in[1] ?? ''))),
                ];
            }
        }

        $this->perOwner($report, 'edition_teams', EditionTeam::class, 'edition_id', $owners, $wanted,
            fn (Model $row) => $row instanceof EditionTeam ? EntityWriter::editionTeamKey(EntityWriter::editionTeamRow($row)) : '',
            EntityWriter::editionTeamKey(...),
            fn (int $id, array $rows) => $this->writer->replaceEditionTeams($id, $rows));
    }

    private function squads(CatalogueSnapshot $snapshot, SyncReport $report): void
    {
        $wanted = [];
        foreach ($snapshot->stream('openfootball/squads') as $line) {
            $editionId = $this->editionIds[Competitions::qidOf($line['competition']).'|'.$line['season']] ?? null;
            if ($editionId === null || $line['person'] === null) {
                continue;
            }
            $wanted[$editionId][] = [
                'team_id' => $this->ids[$line['team']], 'team_kind' => $this->kinds[$line['team']], 'person_id' => $this->ids[$line['person']],
                'shirt_number' => $line['shirt'], ...$this->provenance(FactSource::Openfootball, $line['ref'], $line['retrieved']),
            ];
        }

        $this->perOwner($report, 'squads', Squad::class, 'edition_id', array_values($this->editionIds), $wanted,
            fn (Model $row) => $row instanceof Squad ? EntityWriter::squadKey(EntityWriter::squadRow($row)) : '',
            EntityWriter::squadKey(...),
            fn (int $id, array $rows) => $this->writer->replaceSquads($id, $rows));
    }

    /**
     * Season winners: Wikidata's against openfootball's (the first team of a complete league table, the winner of the
     * one match of round "Final" in any other competition). An openfootball winner of an edition that is not in the
     * snapshot is not written.
     *
     * @param  list<array<string, mixed>>  $editions
     * @param  array<string, array{teams: array<string, array<string, int|null>>, winner: ?string, ref: string, retrieved: string}>  $tables
     */
    private function honours(array $editions, FactIndex $index, array $tables, SyncReport $report): void
    {
        $winners = [];
        foreach ($tables as $key => $table) {
            if ($table['winner'] !== null) {
                [$competition, $season] = explode('|', $key, 2);
                $winners[] = ['competition' => $competition, 'season' => $season, 'team' => $table['winner'], 'ref' => $table['ref'], 'retrieved' => $table['retrieved']];
            }
        }
        foreach ($index->finals() as $key => $matches) {
            $final = $matches[0];
            $score = $final['et'] ?? $final['score'];
            $winner = null;
            if (count($matches) === 1 && $score !== null) {
                if ($score[0] !== $score[1]) {
                    $winner = $score[0] > $score[1] ? $final['home'] : $final['away'];
                } elseif ($final['pens'] !== null && $final['pens'][0] !== $final['pens'][1]) {
                    $winner = $final['pens'][0] > $final['pens'][1] ? $final['home'] : $final['away'];
                }
            }
            if ($winner !== null) {
                [$competition, $season] = explode('|', $key, 2);
                $winners[] = ['competition' => $competition, 'season' => $season, 'team' => $winner, 'ref' => $final['ref'], 'retrieved' => $final['retrieved']];
            }
        }

        $facts = array_values(array_filter($this->reconciler->winners($winners, $editions)['facts'], fn (array $fact) => isset($this->editionIds[$fact['key']])));
        $this->confirmations['honours'] = Reconciler::counts($facts);

        $retrievedOf = [];
        foreach ($editions as $edition) {
            $retrievedOf["{$edition['competition']}|{$edition['season']}"] = $edition['retrieved'];
        }
        $wanted = [];
        foreach ($facts as $fact) {
            $retrieved = array_map(
                fn (string $source, array $row) => $source === Reconciler::WIKIDATA ? $retrievedOf[$fact['key']] : $row['retrieved'],
                $fact['sources'], array_values(array_filter([$fact['row'], $fact['other']])),
            );
            $wanted[$this->editionIds[$fact['key']]][] = [
                'winner_id' => $this->ids[$fact['row']['team']],
                ...$this->factProvenance($fact, $retrieved[0], $retrieved[1] ?? null),
            ];
        }

        $this->perOwner($report, 'honours', Honour::class, 'edition_id', array_values($this->editionIds), $wanted,
            fn (Model $row) => $row instanceof Honour ? EntityWriter::honourKey(EntityWriter::honourRow($row)) : '',
            EntityWriter::honourKey(...),
            fn (int $id, array $rows) => $this->writer->replaceHonours($id, $rows));
    }

    /**
     * Matches, year by year (every year with a stored or a wanted match), and each year's goals and shootouts. Only
     * one year's rows are in memory: a match is paired with another of its own date, a goal with its match.
     */
    private function matches(CatalogueSnapshot $snapshot, FactIndex $index, SyncReport $report): void
    {
        $doGoals = $snapshot->has('openfootball/goals') || $snapshot->has('martj42/goals');
        $doShootouts = $snapshot->has('openfootball/matches') || $snapshot->has('martj42/shootouts');
        // A section the snapshot does not have is left alone: a stored match, goal or shootout is compared and deleted
        // only when one of its sources is a source whose file is in the snapshot.
        $matchSources = $this->sourcesWith($snapshot, ['openfootball' => 'openfootball/matches', 'martj42' => 'martj42/matches']);
        $goalSources = $this->sourcesWith($snapshot, ['openfootball' => 'openfootball/goals', 'martj42' => 'martj42/goals']);
        $shootoutSources = $this->sourcesWith($snapshot, ['openfootball' => 'openfootball/matches', 'martj42' => 'martj42/shootouts']);
        $none = [Reconciler::CONFIRMED => 0, Reconciler::SINGLE => 0, Reconciler::CONFLICTING => 0];
        $this->confirmations['matches'] = $none;
        if ($doGoals) {
            $this->confirmations['goals'] = $none;
        }
        if ($doShootouts) {
            $this->confirmations['shootouts'] = $none;
        }

        $years = array_unique([...$index->years(), ...array_map(intval(...), FootballMatch::query()->distinct()->pluck('played_year')->all())]);
        sort($years);
        foreach ($years as $year) {
            $open = $index->rows('openfootball/matches', $year);
            $martjMatches = $index->rows('martj42/matches', $year);
            $openGoals = $index->rows('openfootball/goals', $year);
            $martjGoals = $index->rows('martj42/goals', $year);
            $intl = $this->reconciler->internationals($open, $openGoals, $martjMatches, $martjGoals, $index->shootouts($year));

            $matchFacts = $intl['matches'];
            $shootoutFacts = $intl['shootouts'];
            foreach ($open as $match) {
                if (in_array($match['competition'], Reconciler::INTERNATIONAL_COMPETITIONS, true)) {
                    continue;
                }
                $key = "{$match['date']}|{$match['home']}|{$match['away']}";
                $matchFacts[] = $this->openfootballFact('match', $key, $match);
                if ($match['pens'] !== null && $match['pens'][0] !== $match['pens'][1]) {
                    $shootoutFacts[] = $this->openfootballFact('shootout', $key, [
                        'match' => $match['ref'], 'winner' => $match['pens'][0] > $match['pens'][1] ? $match['home'] : $match['away'], 'pens' => $match['pens'], 'ref' => $match['ref'],
                    ]);
                }
            }
            $goalFacts = $intl['goals'];

            if ($year === 2022 && $index->worldCup2022() >= self::WORLD_CUP_2022_MATCHES) {
                $this->checkLines = ReferenceChecks::worldCup2022($open, $openGoals, $martjMatches, $martjGoals, $goalFacts, [...$snapshot->lines('review'), ...$intl['review']])->lines;
            }
            $openByRef = array_column($open, null, 'ref');
            unset($open, $martjMatches, $openGoals, $martjGoals, $intl);

            $rows = [];
            $keyOfRef = [];
            foreach ($matchFacts as $fact) {
                $row = $this->matchRow($fact);
                $key = "{$row['played_on']}|{$row['home_team_id']}|{$row['away_team_id']}";
                $rows[] = $row;
                foreach ($fact['refs'] as $ref) {
                    $keyOfRef[$ref] = $key;
                }
            }

            $goals = [];
            foreach ($goalFacts as $fact) {
                if (isset($keyOfRef[$fact['row']['match']])) {
                    $goals[$keyOfRef[$fact['row']['match']]][] = $this->goalRow($fact);
                }
            }
            $shootouts = [];
            foreach ($shootoutFacts as $fact) {
                if (isset($keyOfRef[$fact['row']['match']])) {
                    $shootouts[$keyOfRef[$fact['row']['match']]] = $this->shootoutRow($fact, $openByRef);
                }
            }
            $this->countFacts('matches', $matchFacts);
            if ($doGoals) {
                $this->countFacts('goals', $goalFacts);
            }
            if ($doShootouts) {
                $this->countFacts('shootouts', $shootoutFacts);
            }
            unset($matchFacts, $goalFacts, $shootoutFacts, $keyOfRef, $openByRef);

            $from = sprintf('%04d-01-01', $year);
            $to = sprintf('%04d-12-31', $year);
            $result = $this->writer->replaceMatches($rows, $from, $to, $matchSources);
            $report->add('matches', SyncReport::CREATED, $result['created']);
            $report->add('matches', SyncReport::UPDATED, $result['updated']);
            $report->add('matches', SyncReport::DELETED, $result['deleted']);
            $report->add('matches', SyncReport::UNCHANGED, count($rows) - $result['created'] - $result['updated']);

            $ids = [];
            $goalIds = [];
            $shootoutIds = [];
            foreach (FootballMatch::query()->whereBetween('played_on', [$from, $to])->get(['id', 'played_on', 'home_team_id', 'away_team_id', 'source', 'second_source']) as $match) {
                $key = "{$match->played_on->format('Y-m-d')}|{$match->home_team_id}|{$match->away_team_id}";
                $ids[$key] = $match->id;
                if (in_array($match->source, $goalSources, true) || in_array($match->second_source, $goalSources, true)) {
                    $goalIds[$key] = $match->id;
                }
                if (in_array($match->source, $shootoutSources, true) || in_array($match->second_source, $shootoutSources, true)) {
                    $shootoutIds[$key] = $match->id;
                }
            }

            if ($doGoals) {
                $wanted = [];
                foreach ($goalIds as $key => $id) {
                    $wanted[$id] = $goals[$key] ?? [];
                }
                $this->perOwner($report, 'goals', Goal::class, 'match_id', array_values($goalIds), $wanted,
                    fn (Model $row) => $row instanceof Goal ? EntityWriter::goalKey(EntityWriter::goalRow($row)) : '',
                    EntityWriter::goalKey(...),
                    fn (int $id, array $goalRows) => $this->writer->replaceGoals($id, $goalRows));
            }
            if ($doShootouts) {
                $wanted = [];
                foreach ($shootoutIds as $key => $id) {
                    if (isset($shootouts[$key])) {
                        $wanted[] = ['match_id' => $id, ...$shootouts[$key]];
                    }
                }
                $stored = [];
                foreach (array_chunk(array_values($shootoutIds), self::CHUNK) as $chunk) {
                    foreach (Shootout::query()->whereIn('match_id', $chunk)->get() as $shootout) {
                        $stored[] = EntityWriter::shootoutKey(EntityWriter::shootoutRow($shootout));
                    }
                }
                $this->replace($report, 'shootouts', $stored, array_map(EntityWriter::shootoutKey(...), $wanted),
                    fn () => $this->writer->replaceShootouts(array_values($shootoutIds), $wanted));
            }
        }

        if ($this->withoutEdition !== []) {
            ksort($this->withoutEdition);
            $report->note('matches without an edition: '.implode(', ', array_map(fn (string $key, int $count) => "$key: $count", array_keys($this->withoutEdition), $this->withoutEdition)));
        }
    }

    /**
     * The sources of the sections the snapshot has: $files maps a source to the file of the section.
     *
     * @param  array<string, string>  $files
     * @return list<FactSource>
     */
    private function sourcesWith(CatalogueSnapshot $snapshot, array $files): array
    {
        $sources = [];
        foreach ($files as $source => $file) {
            if ($snapshot->has($file)) {
                $sources[] = FactSource::from($source);
            }
        }

        return $sources;
    }

    /**
     * Adds the confirmation counts of one year's facts to the run's.
     *
     * @param  list<Fact>  $facts
     */
    private function countFacts(string $kind, array $facts): void
    {
        foreach (Reconciler::counts($facts) as $confirmation => $count) {
            $this->confirmations[$kind][$confirmation] += $count;
        }
    }

    /**
     * A fact only openfootball gives (a league or Champions League match, its shootout).
     *
     * @param  array<string, mixed>  $row
     * @return Fact
     */
    private function openfootballFact(string $type, string $key, array $row): array
    {
        return [
            'type' => $type, 'key' => $key, 'confirmation' => Reconciler::SINGLE, 'source' => Reconciler::OPENFOOTBALL,
            'sources' => [Reconciler::OPENFOOTBALL], 'refs' => [$row['ref']], 'row' => $row, 'other' => null,
        ];
    }

    /**
     * The match row of a fact. An openfootball row (alone or paired) gives the teams, round, edition and scores
     * (home_score is the score after extra time), the martj42 row of a pair the tournament, city, country and neutral;
     * a martj42 match has no round and no edition.
     *
     * @param  Fact  $fact
     * @return array<string, mixed>
     */
    private function matchRow(array $fact): array
    {
        $row = $fact['row'];
        $other = $fact['other'];
        if ($fact['source'] === Reconciler::OPENFOOTBALL) {
            $score = $row['et'] ?? $row['score'];
            $editionId = $this->editionIds[Competitions::qidOf($row['competition']).'|'.$row['season']] ?? null;
            if ($editionId === null) {
                $this->withoutEdition["{$row['competition']} {$row['season']}"] = ($this->withoutEdition["{$row['competition']} {$row['season']}"] ?? 0) + 1;
            }
            $columns = [
                'edition_id' => $editionId,
                'tournament' => $other['tournament'] ?? null, 'round' => $row['round'],
                'home_score' => $score[0], 'away_score' => $score[1],
                'home_ht' => $row['ht'][0] ?? null, 'away_ht' => $row['ht'][1] ?? null,
                'home_et' => $row['et'][0] ?? null, 'away_et' => $row['et'][1] ?? null,
                'home_pens' => $row['pens'][0] ?? null, 'away_pens' => $row['pens'][1] ?? null,
                'neutral' => $other['neutral'] ?? null, 'city' => $other['city'] ?? null, 'country' => $other['country'] ?? null,
            ];
        } else {
            $columns = [
                'edition_id' => null, 'tournament' => $row['tournament'], 'round' => null,
                'home_score' => $row['score'][0], 'away_score' => $row['score'][1],
                'neutral' => $row['neutral'], 'city' => $row['city'], 'country' => $row['country'],
            ];
        }

        return [
            ...$columns,
            'played_on' => $row['date'],
            'home_team_id' => $this->ids[$row['home']], 'home_team_kind' => $this->kinds[$row['home']],
            'away_team_id' => $this->ids[$row['away']], 'away_team_kind' => $this->kinds[$row['away']],
            ...$this->factProvenance($fact, $row['retrieved'], $other['retrieved'] ?? null),
        ];
    }

    /**
     * @param  Fact  $fact
     * @return array<string, mixed>
     */
    private function goalRow(array $fact): array
    {
        $row = $fact['row'];

        return [
            'team_id' => $this->ids[$row['team']], 'team_kind' => $this->kinds[$row['team']],
            'person_id' => $row['scorer'] === null ? null : $this->ids[$row['scorer']],
            'scorer_name' => $row['scorer_name'], 'minute' => $row['minute'], 'stoppage' => $row['stoppage'] ?? null,
            'penalty' => $row['penalty'], 'own_goal' => $row['own_goal'],
            ...$this->factProvenance($fact, $row['retrieved'], $fact['other']['retrieved'] ?? null),
        ];
    }

    /**
     * The shootout row of a fact, without its match: an openfootball shootout has no retrieval date of its own (the
     * match's), martj42 gives the first shooter.
     *
     * @param  Fact  $fact
     * @param  array<string, array<string, mixed>>  $openByRef
     * @return array<string, mixed>
     */
    private function shootoutRow(array $fact, array $openByRef): array
    {
        $row = $fact['row'];
        $other = $fact['other'];
        $first = $row['first_shooter'] ?? $other['first_shooter'] ?? null;

        return [
            'winner_team_id' => $this->ids[$row['winner']], 'winner_team_kind' => $this->kinds[$row['winner']],
            'first_shooter_team_id' => $first === null ? null : $this->ids[$first],
            'first_shooter_team_kind' => $first === null ? null : $this->kinds[$first],
            ...$this->factProvenance($fact, $row['retrieved'] ?? $openByRef[$row['match']]['retrieved'], $other['retrieved'] ?? null),
        ];
    }

    private function idOf(mixed $qid): ?int
    {
        return is_string($qid) ? $this->ids[$qid] : null;
    }
}
