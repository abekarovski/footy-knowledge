<?php

namespace App\Lexicon;

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\JsonLines;
use App\Content\ContentPack;
use App\Content\SyncReport;
use App\Enums\LexiconSource;
use App\Models\Entity;
use App\Models\LexiconWord;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Derives the Longest Word words of footballers, clubs and nations (lexicon_words, source `entity`) from the catalogue
 * snapshot, like App\Scopes\ScopeResolver derives the scope tables: never written by hand, idempotent, writing only
 * what differs. Longest Word accepts them and its computer may play them; it never seeds a board from them.
 *
 * The notable subset, from the snapshot files:
 * - clubs: those of clubs.jsonl that played in one of the eight competitions the snapshot holds
 *   (App\Catalogue\Fetch\Competitions): a team of an edition (editions.jsonl) or of an openfootball match or squad;
 * - people: those with a spell at such a club or at a national team (national_teams.jsonl);
 * - every nation.
 *
 * The words of an entity (NameWords), from its name (the content pack's name of a pack entity, else the snapshot's):
 * its names of one word (the name, the pack's aliases and the names of names.jsonl), and a person's family name.
 *
 * Rows, in one transaction:
 * - a word without a row is inserted (`entity`, enabled);
 * - `display` is the name of the producer with the lowest QID number, cut to 60 characters; `entity_id` the entity of
 *   the only producer, null with several or when that entity is not in the database;
 * - an `entity` row is updated when these differ, enabled while its word derives and disabled (kept) when not;
 * - a disabled `seed` row (its word left the content pack) whose word derives becomes an enabled `entity` row;
 * - no other row (enabled `seed`, `term`, `suggestion`) is ever touched. A pending word suggestion is no row here and
 *   stays as it is: the word it names is accepted once its row is enabled.
 *
 * The snapshot is not validated here (catalogue:sync does that); it is read line by line (JsonLines), so people.jsonl
 * is never in memory as a whole.
 *
 * @phpstan-type Word array{number: int, display: string, producer: string|null}
 * @phpstan-type Notable array{people: int, without_family: int, clubs: int, nations: int}
 */
class EntityLexicon
{
    /** The section of derive()'s report. */
    public const string SECTION = 'entity_words';

    /** lexicon_words.display */
    private const int DISPLAY_MAX = 60;

    /** Rows per insert or update statement and QIDs per lookup. */
    private const int CHUNK = 1000;

    /** Attempts of the transaction (see ContentSync::ATTEMPTS). */
    private const int ATTEMPTS = 3;

    /**
     * Brings the `entity` rows of lexicon_words in line with the snapshot in $cataloguePath; with $dryRun it only
     * reports what it would do. The report counts the rows in its one section and notes what the words came from.
     *
     * @throws InvalidArgumentException when a required snapshot file is missing, before anything is written: every
     *                                  word of it would be disabled
     */
    public function derive(string $cataloguePath, bool $dryRun = false): SyncReport
    {
        $path = mb_rtrim($cataloguePath, '/');
        foreach (CatalogueSnapshot::REQUIRED as $file) {
            if (! is_file("$path/$file.jsonl")) {
                throw new InvalidArgumentException("The catalogue snapshot in $path has no $file.jsonl: no word was derived.");
            }
        }
        [$words, $notable] = $this->words($path);

        return DB::transaction(fn (): SyncReport => $this->apply($words, $notable, $dryRun), self::ATTEMPTS);
    }

    /**
     * Every word the snapshot gives, with its display name and its only producer (null with several), and how many
     * entities it came from.
     *
     * @return array{array<string, Word>, Notable}
     */
    private function words(string $path): array
    {
        $pack = $this->pack();
        $names = [];
        foreach ($this->lines($path, 'names') as $line) {
            $oneWords = NameWords::oneWords($line['names']);
            if ($oneWords !== []) {
                $names[$line['qid']] = $oneWords;
            }
        }
        $words = [];
        $add = function (string $qid, string $name, ?string $family) use (&$words, $pack, $names): void {
            $found = [...NameWords::oneWords([$name, ...($pack[$qid]['aliases'] ?? [])]), ...($names[$qid] ?? [])];
            if ($family !== null) {
                $found[] = $family;
            }
            $number = (int) mb_substr($qid, 1);
            foreach ($found as $word) {
                if (! isset($words[$word])) {
                    $words[$word] = ['number' => $number, 'display' => mb_substr($name, 0, self::DISPLAY_MAX), 'producer' => $qid];

                    continue;
                }
                if ($words[$word]['producer'] !== $qid) {
                    $words[$word]['producer'] = null;
                }
                if ($number < $words[$word]['number']) {
                    $words[$word]['number'] = $number;
                    $words[$word]['display'] = mb_substr($name, 0, self::DISPLAY_MAX);
                }
            }
        };

        $clubs = $this->notableClubs($path);
        $teams = $clubs;
        foreach ($this->lines($path, 'national_teams') as $line) {
            $teams[$line['qid']] = true;
        }

        $notable = ['people' => 0, 'without_family' => 0, 'clubs' => 0, 'nations' => 0];
        foreach ($this->lines($path, 'people') as $line) {
            if (! array_any($line['spells'], fn (array $spell) => isset($teams[$spell['team']]))) {
                continue;
            }
            $name = $pack[$line['qid']]['name'] ?? $line['name'];
            $family = NameWords::family($name, $line['nation']);
            $add($line['qid'], $name, $family);
            $notable['people']++;
            $notable['without_family'] += $family === null ? 1 : 0;
        }
        foreach ($this->lines($path, 'clubs') as $line) {
            if (isset($clubs[$line['qid']])) {
                $add($line['qid'], $pack[$line['qid']]['name'] ?? $line['name'], null);
                $notable['clubs']++;
            }
        }
        foreach ($this->lines($path, 'nations') as $line) {
            $add($line['qid'], $pack[$line['qid']]['name'] ?? $line['name'], null);
            $notable['nations']++;
        }

        return [$words, $notable];
    }

    /**
     * The QIDs of the clubs of clubs.jsonl that played in one of the snapshot's competitions.
     *
     * @return array<string, true>
     */
    private function notableClubs(string $path): array
    {
        $played = [];
        foreach ($this->lines($path, 'editions') as $line) {
            foreach ($line['teams'] as $team) {
                $played[$team['team']] = true;
            }
        }
        foreach ($this->lines($path, 'openfootball/matches') as $line) {
            $played[$line['home']] = true;
            $played[$line['away']] = true;
        }
        foreach ($this->lines($path, 'openfootball/squads') as $line) {
            $played[$line['team']] = true;
        }

        // The teams above are clubs and national teams: only the clubs.
        $clubs = [];
        foreach ($this->lines($path, 'clubs') as $line) {
            if (isset($played[$line['qid']])) {
                $clubs[$line['qid']] = true;
            }
        }

        return $clubs;
    }

    /**
     * Name and aliases of the content pack's entities (config content.path) by QID: the pack owns them.
     *
     * @return array<string, array{name: string, aliases: list<string>}>
     */
    private function pack(): array
    {
        $entities = [];
        foreach (ContentPack::load((string) config('content.path'))->entities() as $entity) {
            if (is_string($entity['qid'] ?? null) && is_string($entity['name'] ?? null)) {
                $entities[$entity['qid']] = [
                    'name' => $entity['name'],
                    'aliases' => array_values(array_map(fn (array $alias) => (string) $alias['alias'], $entity['aliases'] ?? [])),
                ];
            }
        }

        return $entities;
    }

    /**
     * The decoded lines of one snapshot file; none for an optional file that is not there.
     *
     * @return iterable<int, array<string, mixed>>
     */
    private function lines(string $path, string $file): iterable
    {
        return is_file("$path/$file.jsonl") ? JsonLines::read("$path/$file.jsonl") : [];
    }

    /**
     * Writes (unless $dryRun) the difference between the derived words and the stored rows, and reports it.
     *
     * @param  array<string, Word>  $words
     * @param  Notable  $notable
     */
    private function apply(array $words, array $notable, bool $dryRun): SyncReport
    {
        $report = new SyncReport([self::SECTION]);
        $stored = DB::table('lexicon_words')->lockForUpdate()->get(['id', 'word', 'display', 'source', 'entity_id', 'enabled'])->keyBy('word');

        // The words whose row is this class's to write: none yet, an entity row, or a disabled seed row.
        $own = [];
        foreach ($words as $word => $derived) {
            $row = $stored->get($word);
            if ($row === null || $row->source === LexiconSource::Entity->value || ($row->source === LexiconSource::Seed->value && ! $row->enabled)) {
                $own[$word] = $derived;
            }
        }
        $ids = $this->entityIds($own);

        $insert = [];
        $several = 0;
        $now = now();
        foreach ($own as $word => $derived) {
            $several += $derived['producer'] === null ? 1 : 0;
            $wanted = [
                'display' => $derived['display'],
                'source' => LexiconSource::Entity->value,
                'entity_id' => $derived['producer'] === null ? null : ($ids[$derived['producer']] ?? null),
                'enabled' => true,
            ];
            $row = $stored->get($word);
            if ($row === null) {
                $insert[] = ['word' => $word, 'length' => mb_strlen($word), ...$wanted, 'created_at' => $now, 'updated_at' => $now];
                $report->add(self::SECTION, SyncReport::CREATED);

                continue;
            }
            $entityId = $row->entity_id === null ? null : (int) $row->entity_id;
            if ($row->enabled && $row->display === $wanted['display'] && $entityId === $wanted['entity_id']) {
                $report->add(self::SECTION, SyncReport::UNCHANGED);

                continue;
            }
            if (! $dryRun) {
                LexiconWord::query()->whereKey($row->id)->update($wanted);
            }
            $report->add(self::SECTION, $row->enabled ? SyncReport::UPDATED : SyncReport::ENABLED);
        }

        // The entity rows whose word no longer derives are disabled and kept.
        $disable = [];
        foreach ($stored as $word => $row) {
            if ($row->source !== LexiconSource::Entity->value || isset($words[$word])) {
                continue;
            }
            if ($row->enabled) {
                $disable[] = (int) $row->id;
            } else {
                $report->add(self::SECTION, SyncReport::UNCHANGED);
            }
        }
        $report->add(self::SECTION, SyncReport::DISABLED, count($disable));

        if (! $dryRun) {
            foreach (array_chunk($insert, self::CHUNK) as $rows) {
                DB::table('lexicon_words')->insert($rows);
            }
            foreach (array_chunk($disable, self::CHUNK) as $chunk) {
                LexiconWord::query()->whereKey($chunk)->update(['enabled' => false]);
            }
        }

        $report->note("notable: {$notable['people']} people ({$notable['without_family']} without a family word), {$notable['clubs']} clubs, {$notable['nations']} nations");
        $report->note('words: '.count($words).' derived, '.(count($words) - count($own)).' in the list from another source, '.count($own)." entity words, $several of them with several producers");

        return $report;
    }

    /**
     * The entity id of every only producer that is in the database, by QID.
     *
     * @param  array<string, Word>  $words
     * @return array<string, int>
     */
    private function entityIds(array $words): array
    {
        $qids = [];
        foreach ($words as $word) {
            if ($word['producer'] !== null) {
                $qids[$word['producer']] = true;
            }
        }
        $ids = [];
        foreach (array_chunk(array_keys($qids), self::CHUNK) as $chunk) {
            foreach (Entity::query()->whereIn('wikidata_qid', $chunk)->toBase()->get(['id', 'wikidata_qid']) as $entity) {
                $ids[(string) $entity->wikidata_qid] = (int) $entity->id;
            }
        }

        return $ids;
    }
}
