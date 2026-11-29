<?php

namespace App\Catalogue;

use App\Content\SyncReport;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Entity;
use App\Models\Nation;
use App\Models\Person;
use App\Models\Spell;
use App\Models\Stadium;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Brings the database in line with a valid catalogue snapshot, idempotently, in one transaction (a dry run rolls it
 * back), run again from the start after a deadlock (ATTEMPTS). Entities are matched by QID only, in the order
 * nations, stadiums, clubs with their home stadiums, people with their player spells. Everything stored is read
 * first, in chunks, and compared here: the writer is called only for what differs, so a second run sends no write.
 *
 * Entities of the content pack keep their pack name and aliases; the others take the snapshot name, with no other
 * alias. Entities that left the snapshot are never deleted, and the spells of people absent from it, like every
 * coach spell, are never touched. All writes go through EntityWriter.
 */
class CatalogueSync
{
    public const array SECTIONS = ['nations', 'stadiums', 'clubs', 'people', 'spells', 'club_stadiums'];

    /** Attempts of the sync transaction (see ContentSync::ATTEMPTS). */
    private const int ATTEMPTS = 3;

    /** Lines read from the database per query. */
    private const int CHUNK = 1000;

    /** @var array<string, int> entity id by QID of every snapshot entity synced so far */
    private array $ids = [];

    public function __construct(private readonly EntityWriter $writer) {}

    /**
     * Runs CatalogueSnapshot::checkDatabase() on the snapshot first (nothing again when the caller already did).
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

        // As in ContentSync: a dry run throws this sentinel at the end of the transaction to roll it back.
        $dryRunRollback = new LogicException('Catalogue sync dry run: roll back');
        $report = null;
        try {
            return DB::transaction(function () use ($snapshot, $packNames, $dryRun, $dryRunRollback, &$report): SyncReport {
                $report = new SyncReport(self::SECTIONS);
                $this->ids = [];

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

                $clubs = $snapshot->lines('clubs');
                $this->entities(EntityKind::Club, 'clubs', $clubs, $packNames, $report,
                    fn (array $line) => ['nation_id' => $this->idOf($line['nation']), 'city' => $line['city'], 'founded_year' => $line['founded_year']]);
                $this->clubStadiums($clubs, $report);

                $people = $snapshot->lines('people');
                $this->entities(EntityKind::Person, 'people', $people, $packNames, $report,
                    fn (array $line) => [
                        'born_on' => CatalogueSnapshot::date($line['born'])[0],
                        'nation_id' => $this->idOf($line['nation']),
                        'position' => $line['position'],
                    ]);
                $this->spells($people, $report);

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
     * the stored ones (stored(): same keys, same formats), and the name of an entity the pack does not own with the
     * line's name. An entity in $written was already written in this sync (releaseFifaCodes()) and counts as
     * updated even when it is in line now.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, string>  $packNames
     * @param  Closure(array<string, mixed>): array<string, mixed>  $wanted
     * @param  array<int, true>  $written
     */
    private function entities(EntityKind $kind, string $section, array $lines, array $packNames, SyncReport $report, Closure $wanted, array $written = []): void
    {
        $childClass = match ($kind) {
            EntityKind::Nation => Nation::class,
            EntityKind::Stadium => Stadium::class,
            EntityKind::Club => Club::class,
            default => Person::class,
        };

        foreach (array_chunk($lines, self::CHUNK) as $chunk) {
            $entities = Entity::query()->whereIn('wikidata_qid', array_column($chunk, 'qid'))->get(['id', 'kind', 'name', 'wikidata_qid'])
                ->keyBy('wikidata_qid');
            $children = $childClass::query()->whereIn('entity_id', $entities->pluck('id')->all())->get()->keyBy('entity_id');

            foreach ($chunk as $line) {
                $qid = $line['qid'];
                $attributes = $wanted($line);
                $packName = $packNames[$qid] ?? null;
                $entity = $entities->get($qid);

                if ($entity === null) {
                    $entity = $this->writer->syncCatalogue($kind, $qid, $packName ?? $line['name'], $attributes, $packName !== null);
                    $report->add($section, SyncReport::CREATED);
                } else {
                    $child = $children->get($entity->id);
                    $renamed = $packName === null && $entity->name !== $line['name'];
                    if ($renamed || $child === null || $this->stored($child) !== $attributes) {
                        $this->writer->syncCatalogue($kind, $qid, $packName ?? $line['name'], $attributes, $packName !== null);
                        $report->add($section, SyncReport::UPDATED);
                    } else {
                        $report->add($section, isset($written[$entity->id]) ? SyncReport::UPDATED : SyncReport::UNCHANGED);
                    }
                }
                $this->ids[$qid] = $entity->id;
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $clubs
     */
    private function clubStadiums(array $clubs, SyncReport $report): void
    {
        foreach (array_chunk($clubs, self::CHUNK) as $chunk) {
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
     * @param  list<array<string, mixed>>  $people
     */
    private function spells(array $people, SyncReport $report): void
    {
        foreach (array_chunk($people, self::CHUNK) as $chunk) {
            $stored = [];
            $ids = array_map(fn (array $line) => $this->ids[$line['qid']], $chunk);
            foreach (Spell::query()->whereIn('person_id', $ids)->where('role', SpellRole::Player)->get() as $spell) {
                $stored[$spell->person_id][] = EntityWriter::spellKey(EntityWriter::spellRow($spell));
            }

            foreach ($chunk as $line) {
                $personId = $this->ids[$line['qid']];
                $rows = array_map(function (array $spell) {
                    [$startedOn, $startedYear] = CatalogueSnapshot::date($spell['start']);
                    [$endedOn, $endedYear] = CatalogueSnapshot::date($spell['end']);

                    return [
                        'team_id' => $this->ids[$spell['club']], 'team_kind' => EntityKind::Club, 'started_on' => $startedOn, 'ended_on' => $endedOn,
                        'started_year' => $startedYear, 'ended_year' => $endedYear, 'is_loan' => $spell['loan'],
                    ];
                }, $line['spells']);
                $this->replace($report, 'spells', $stored[$personId] ?? [], array_map(EntityWriter::spellKey(...), $rows),
                    fn () => $this->writer->replaceSpells($personId, $rows));
            }
        }
    }

    /**
     * Compares the stored rows of one owner with the wanted ones as multisets of keys and calls $replace only
     * when they differ.
     *
     * @param  list<string>  $stored
     * @param  list<string>  $wanted
     * @param  Closure(): array{created: int, deleted: int}  $replace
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
        $report->add($section, SyncReport::CREATED, $result['created']);
        $report->add($section, SyncReport::DELETED, $result['deleted']);
        $report->add($section, SyncReport::UNCHANGED, count($wanted) - $result['created']);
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
            $child instanceof Person => [
                'born_on' => $child->born_on?->format('Y-m-d'),
                'nation_id' => self::int($child->nation_id),
                'position' => $child->position?->value,
            ],
            default => throw new LogicException('No catalogue columns for '.$child::class),
        };
    }

    private function idOf(mixed $qid): ?int
    {
        return is_string($qid) ? $this->ids[$qid] : null;
    }
}
