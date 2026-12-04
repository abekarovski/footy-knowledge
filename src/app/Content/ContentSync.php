<?php

namespace App\Content;

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\LexiconSource;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\ScopeKind;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\LexiconWord;
use App\Models\Puzzle;
use App\Models\Scope;
use App\Puzzles\AssociationsSchema;
use App\Puzzles\PuzzleLockedException;
use App\Support\TextNormalizer;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Brings the database in line with a valid content pack, idempotently, in one transaction (a dry run rolls it
 * back), run again from the start after a deadlock (ATTEMPTS). run() syncs the hand-written files and the generated
 * Quickfire file, runGenerated() the generated Associations files (ContentPack::GENERATED_FILES), after the catalogue
 * because their items name its entities. Entities are matched by QID (EntityWriter::syncByQid), puzzles by (game,
 * source (seed or generated), label = key, compared case-sensitively), the current one being the newest row. A puzzle a
 * round used keeps its content and solution: a change to them is a new row that supersedes it, and it is retired. Its
 * context (puzzles.context_id), difficulty, tags, facts_as_of and, on a Connections puzzle, its category are metadata
 * and change in place.
 * Puzzles and words that left the pack are retired or disabled, never deleted, each sync only those of its own game and
 * source (the generated Connections puzzles are App\Content\Generation\ConnectionsGenerator's, the generated Step by
 * Step ones App\Content\Generation\StepByStepSync's, which writes them through puzzleByKey()); other sources are never
 * touched, except a disabled word the pack lists: the pack enables it as a seed word, so it can disable it again.
 * An entity word (App\Lexicon\EntityLexicon), enabled or not, becomes a seed word too when the pack lists it, with the
 * pack's form: only seed and term words can seed a Longest Word board.
 * Scopes are matched by slug, created or updated, and never deleted (round_sets.scope_id may reference one).
 */
class ContentSync
{
    /** Pack section of each puzzle game. */
    private const array GAMES = [
        'quickfire' => Game::Quickfire,
        'connections' => Game::Connections,
        'step_by_step' => Game::StepByStep,
        'associations' => Game::Associations,
    ];

    /**
     * Attempts of the sync transaction. The sync holds row locks on the puzzles it processes until it commits, and a
     * game start takes shared locks on the puzzles it picked (the round_puzzles foreign key check): MySQL can roll
     * either side back as a deadlock victim. DB::transaction() then runs the whole sync again, but only as the
     * outermost transaction: inside another one it rethrows, because MySQL rolled back the whole transaction.
     */
    private const int ATTEMPTS = 3;

    /** QIDs per entity lookup of runGenerated(). */
    private const int QID_CHUNK = 1000;

    /** @var array<string, array{text: string, entity_id: int}> answer objects by QID */
    private array $answers = [];

    public function __construct(private readonly EntityWriter $writer) {}

    /**
     * Syncs the files of the pack that need no catalogue entity beyond the pack's own: the hand-written ones and the
     * generated Quickfire file. Runs ContentPack::checkDatabase() on the pack first.
     *
     * @throws InvalidArgumentException when the pack has errors
     */
    public function run(ContentPack $pack, bool $dryRun = false): SyncReport
    {
        $this->refuseErrors($pack);

        return $this->transaction(SyncReport::SECTIONS, $dryRun, function (SyncReport $report) use ($pack): void {
            $this->answers = [];
            $this->entities($pack, $report);
            $this->puzzles('quickfire', array_map($this->quickfire(...), $pack->quickfire()), $report);
            $this->puzzles('connections', array_map($this->connections(...), $pack->connections()), $report);
            $this->puzzles('step_by_step', array_map($this->stepByStep(...), $pack->stepByStep()), $report);
            $this->puzzles('associations', array_map($this->associations(...), $pack->associations()), $report);
            $this->words($pack->words(), $report);
            $this->scopes($pack->scopes(), $report);
        });
    }

    /**
     * Syncs the generated Associations files the pack has, as puzzles of source generated, one report section per
     * file. Their items name entities by QID that must be stored already (the catalogue's): an item with another is
     * skipped and its puzzle, if any, stays as it is. A published generated puzzle whose key left its file is retired;
     * a file the pack lacks retires nothing. Runs ContentPack::checkDatabase() on the pack first.
     *
     * @throws InvalidArgumentException when the pack has errors
     */
    public function runGenerated(ContentPack $pack, bool $dryRun = false): SyncReport
    {
        $this->refuseErrors($pack);

        return $this->transaction(array_keys(ContentPack::GENERATED_FILES), $dryRun, function (SyncReport $report) use ($pack): void {
            foreach (ContentPack::GENERATED_FILES as $file => $game) {
                if ($pack->hasGenerated($file)) {
                    $this->generatedAssociations($file, $game, $pack->generated($file), $report);
                }
            }
        });
    }

    /**
     * Creates, updates or supersedes the puzzle of $source labelled $key, whose newest row it reads and locks itself;
     * returns the SyncReport action (puzzle()). Run it inside a transaction; it needs nothing run() sets up.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     * @param  list<string>|null  $tags
     */
    public function puzzleByKey(Game $game, PuzzleSource $source, string $key, array $content, array $solution, ?string $factsAsOf, ?int $contextId, ?int $difficulty, ?array $tags, ?PuzzleCategory $category = null): string
    {
        $current = $this->stored(Puzzle::query()->where('game', $game)->where('source', $source)->where('label', $key))[$key] ?? null;

        return $this->puzzle($game, $source, $key, $current, $content, $solution, $factsAsOf, $contextId, $difficulty, $tags, $category);
    }

    /**
     * @throws InvalidArgumentException when the pack has errors
     */
    private function refuseErrors(ContentPack $pack): void
    {
        $pack->checkDatabase();
        if ($pack->errors() !== []) {
            throw new InvalidArgumentException("The content pack has errors:\n".implode("\n", $pack->errors()));
        }
    }

    /**
     * Runs $sync in one transaction, again after a deadlock (ATTEMPTS), and rolls it back on a dry run.
     *
     * @param  array<int, string>  $sections  the sections of the report
     * @param  Closure(SyncReport): void  $sync
     */
    private function transaction(array $sections, bool $dryRun, Closure $sync): SyncReport
    {
        // A dry run throws this sentinel at the end of the transaction, so DB::transaction() rolls it back; it is
        // caught by identity below. It is no concurrency error, so it is never retried.
        $dryRunRollback = new LogicException('Content sync dry run: roll back');
        $report = null;
        try {
            return DB::transaction(function () use ($sections, $dryRun, $sync, $dryRunRollback, &$report): SyncReport {
                // Every attempt starts over: a retry runs against the rolled back database.
                $report = new SyncReport(array_values($sections));
                $sync($report);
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

    private function entities(ContentPack $pack, SyncReport $report): void
    {
        foreach ($pack->entities() as $item) {
            $kind = EntityKind::from($item['kind']);
            $aliases = array_map(fn (array $a) => ['alias' => (string) $a['alias'], 'type' => AliasType::from($a['type'])], $item['aliases'] ?? []);

            $before = Entity::query()->where('wikidata_qid', $item['qid'])->first()
                ?? Entity::query()->where('kind', $kind)->where('name', $item['name'])->whereNull('wikidata_qid')->orderBy('id')->first();
            $snapshot = $before === null ? null : $this->snapshot($before);

            $attributes = $kind === EntityKind::Competition ? ['type' => CompetitionType::from($item['type'])] : [];
            $entity = $this->writer->syncByQid($kind, $item['qid'], $item['name'], $aliases, $attributes);
            $this->answers[$item['qid']] = ['text' => $item['name'], 'entity_id' => $entity->id];

            $report->add('entities', match (true) {
                $snapshot === null => SyncReport::CREATED,
                $snapshot !== $this->snapshot($entity) => SyncReport::UPDATED,
                default => SyncReport::UNCHANGED,
            });
        }
    }

    /**
     * Name, QID, aliases and the child columns the pack sets (a competition's type) of an entity as stored, to tell
     * whether syncByQid() changed it.
     *
     * @return array<string, mixed>
     */
    private function snapshot(Entity $entity): array
    {
        $entity = $entity->fresh() ?? $entity;

        return [
            'name' => $entity->name,
            'qid' => $entity->wikidata_qid,
            'aliases' => $entity->aliases()->orderBy('alias_norm')->get()
                ->map(fn (EntityAlias $a) => [$a->alias, $a->type->value])->all(),
            'type' => $entity->kind === EntityKind::Competition ? $entity->competition?->type->value : null,
        ];
    }

    /** The entity id of a puzzle item's context, null without one. */
    private function context(mixed $qid): ?int
    {
        return is_string($qid) ? $this->answers[$qid]['entity_id'] : null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string, ?int, ?int, ?list<string>, ?PuzzleCategory}
     */
    private function quickfire(array $item): array
    {
        $answer = TextNormalizer::norm($item['answer']);
        $index = array_find_key($item['options'], fn (string $option) => TextNormalizer::norm($option) === $answer);

        return [
            $item['key'], ['question' => $item['question'], 'options' => $item['options']], ['answer_index' => $index],
            $item['facts_as_of'] ?? null, $this->context($item['context'] ?? null), $item['difficulty'], $item['tags'], null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string, ?int, ?int, ?list<string>, ?PuzzleCategory}
     */
    private function connections(array $item): array
    {
        $pairs = array_map(fn (array $pair) => ['left' => $this->answers[$pair['left']], 'right' => $this->answers[$pair['right']]], $item['pairs']);

        return [
            $item['key'], ['title' => $item['title']], ['pairs' => $pairs], $item['facts_as_of'] ?? null,
            $this->context($item['context'] ?? null), null, null, PuzzleCategory::from($item['category']),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string, ?int, int, list<string>, ?PuzzleCategory}
     */
    private function stepByStep(array $item): array
    {
        return [
            $item['key'],
            ['steps' => array_column($item['steps'], 'text')],
            ['answer' => $this->answers[$item['answer']], 'extra_aliases' => $item['extra_aliases'] ?? []],
            $item['facts_as_of'] ?? null,
            $this->context($item['context'] ?? null),
            $item['difficulty'],
            $item['tags'],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string, ?int, ?int, ?list<string>, ?PuzzleCategory}
     */
    private function associations(array $item): array
    {
        return $this->associationsPuzzle($item, fn (array $column) => $this->answers[$column['answer']], $item['facts_as_of'] ?? null, $this->context($item['context'] ?? null));
    }

    /**
     * The puzzle of an Associations item, hand-written or generated; difficulty and tags (QIDs) are the item's.
     *
     * @param  array<string, mixed>  $item
     * @param  Closure(array<string, mixed>): array{text: string, entity_id: int}  $answer  the answer object of a column
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string, ?int, ?int, ?list<string>, ?PuzzleCategory}
     */
    private function associationsPuzzle(array $item, Closure $answer, ?string $factsAsOf, ?int $contextId): array
    {
        $content = [];
        $solution = [];
        foreach ($item['columns'] as $i => $column) {
            $key = AssociationsSchema::KEYS[$i];
            $content[] = ['key' => $key, 'clues' => $column['clues']];
            $solution[] = ['key' => $key, 'answer' => $answer($column), 'extra_aliases' => $column['extra_aliases'] ?? []];
        }
        $final = [
            'text' => $item['final']['text'],
            'accept' => $item['final']['accept'] ?? [],
            'keyword_groups' => $item['final']['keyword_groups'] ?? [],
        ];

        return [$item['key'], ['columns' => $content], ['columns' => $solution, 'final' => $final], $factsAsOf, $contextId, $item['difficulty'], $item['tags'], null];
    }

    /**
     * The generated Associations puzzles of one file. The text of a column's answer is the column's name, the final and
     * the aliases are the item's; a generated item has no context.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function generatedAssociations(string $file, Game $game, array $items, SyncReport $report): void
    {
        $qids = fn (array $item): array => [...array_column($item['columns'], 'answer'), ...$item['tags']];
        $ids = $this->entityIds(array_merge([], ...array_map($qids, $items)));
        // All of them in one locking read, not one per item of a file that holds hundreds.
        $stored = $this->stored(Puzzle::query()->where('game', $game)->where('source', PuzzleSource::Generated));

        foreach ($items as $item) {
            if (array_any($qids($item), fn (string $qid) => ! isset($ids[$qid]))) {
                $report->add($file, SyncReport::SKIPPED);

                continue;
            }
            [$key, $content, $solution, $factsAsOf, $contextId, $difficulty, $tags] = $this->associationsPuzzle(
                $item, fn (array $column) => ['text' => $column['name'], 'entity_id' => $ids[$column['answer']]], $item['facts_as_of'] ?? null, null,
            );
            $report->add($file, $this->puzzle($game, PuzzleSource::Generated, $key, $stored[$key] ?? null, $content, $solution, $factsAsOf, $contextId, $difficulty, $tags));
        }

        // A skipped item's key is in the file: its puzzle stays.
        $published = Puzzle::query()->where('game', $game)->where('source', PuzzleSource::Generated)->where('status', PuzzleStatus::Published);
        $this->retire($file, $published, array_column($items, 'key'), $report);
    }

    /**
     * @param  list<string>  $qids
     * @return array<string, int> the entity id of every QID of $qids that is stored
     */
    private function entityIds(array $qids): array
    {
        $ids = [];
        foreach (array_chunk(array_values(array_unique($qids)), self::QID_CHUNK) as $chunk) {
            foreach (Entity::query()->whereIn('wikidata_qid', $chunk)->get(['id', 'wikidata_qid']) as $entity) {
                $ids[(string) $entity->wikidata_qid] = $entity->id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<array{string, array<string, mixed>, array<string, mixed>, ?string, ?int, ?int, ?list<string>, ?PuzzleCategory}>  $puzzles  key, content, solution, facts_as_of, context entity id, difficulty, tags, category (Connections only)
     */
    private function puzzles(string $section, array $puzzles, SyncReport $report): void
    {
        $game = self::GAMES[$section];
        foreach ($puzzles as [$key, $content, $solution, $factsAsOf, $contextId, $difficulty, $tags, $category]) {
            $report->add($section, $this->puzzleByKey($game, PuzzleSource::Seed, $key, $content, $solution, $factsAsOf, $contextId, $difficulty, $tags, $category));
        }

        $current = Puzzle::query()->where('game', $game)->where('source', PuzzleSource::Seed)->where('status', '!=', PuzzleStatus::Retired);
        $this->retire($section, $current, array_column($puzzles, 0), $report);
    }

    /**
     * Retires the puzzles of $puzzles whose label is not one of $keys.
     *
     * @param  Builder<Puzzle>  $puzzles
     * @param  list<string>  $keys
     */
    private function retire(string $section, Builder $puzzles, array $keys, SyncReport $report): void
    {
        // Labels are compared in PHP: MySQL's collation would match the key "ajax" to the label "Ajax". Selected
        // first, so an unchanged pack sends no UPDATE at all.
        // Looked up by array key (exact, case-sensitive): Quickfire has thousands of items.
        $keys = array_flip($keys);
        $retired = $puzzles->pluck('label', 'id')
            ->reject(fn (?string $label) => $label !== null && isset($keys[$label]))
            ->keys()->all();
        if ($retired !== []) {
            Puzzle::query()->whereKey($retired)->update(['status' => PuzzleStatus::Retired]);
            $report->add($section, SyncReport::RETIRED, count($retired));
        }
    }

    /**
     * The newest puzzle of each label among $puzzles, locked: the row lock makes a game that picked one wait with its
     * round_puzzles insert (the foreign key check takes a shared lock on the row) until the sync commits. The query
     * narrows the rows; a label is matched exactly, case and all, by its use as an array key (see retire()).
     *
     * @param  Builder<Puzzle>  $puzzles
     * @return array<string, Puzzle> by label
     */
    private function stored(Builder $puzzles): array
    {
        $stored = [];
        foreach ($puzzles->orderByDesc('id')->lockForUpdate()->get() as $puzzle) {
            $stored[(string) $puzzle->label] ??= $puzzle;
        }

        return $stored;
    }

    /**
     * Creates, updates or supersedes one puzzle of the source; returns the SyncReport action. Only content and solution
     * are frozen on a played puzzle: facts_as_of, the context, the difficulty, the tags and the category are updated in
     * place.
     *
     * @param  Puzzle|null  $current  the newest stored puzzle of the source with this key, as stored() gives it
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     * @param  list<string>|null  $tags
     */
    private function puzzle(Game $game, PuzzleSource $source, string $key, ?Puzzle $current, array $content, array $solution, ?string $factsAsOf, ?int $contextId, ?int $difficulty, ?array $tags, ?PuzzleCategory $category = null): string
    {
        $published = ['status' => PuzzleStatus::Published, 'facts_as_of' => $factsAsOf, 'context_id' => $contextId, 'difficulty' => $difficulty, 'tags' => $tags, 'category' => $category];

        if ($current === null) {
            $this->create($game, $source, $key, $content, $solution, $published);

            return SyncReport::CREATED;
        }

        $sameData = Puzzle::sameJson($current->content, $content) && Puzzle::sameJson($current->solution, $solution);
        if ($sameData && $current->status === PuzzleStatus::Published && $current->facts_as_of?->format('Y-m-d') === $factsAsOf
            && $current->context_id === $contextId && $current->difficulty === $difficulty && Puzzle::sameJson($current->tags, $tags)
            && $current->category === $category) {
            return SyncReport::UNCHANGED;
        }

        if ($sameData || ! $this->played($current)) {
            $current->fill($published);
            $current->published_at ??= now()->toImmutable();
            if (! $sameData) {
                $current->fill(['content' => $content, 'solution' => $solution]);
            }
            try {
                $current->save();

                return SyncReport::UPDATED;
            } catch (PuzzleLockedException) {
                // A round started using it after all (Puzzle::updating checks again): supersede it instead.
                $current->discardChanges();
            }
        }

        $this->create($game, $source, $key, $content, $solution, [...$published, 'supersedes_id' => $current->id]);
        $current->update(['status' => PuzzleStatus::Retired]);

        return SyncReport::SUPERSEDED;
    }

    /**
     * Whether a round uses the puzzle. A locking read: a plain one reads this transaction's snapshot and misses a
     * round committed after the sync began.
     */
    private function played(Puzzle $puzzle): bool
    {
        return $puzzle->roundPuzzles()->sharedLock()->value('id') !== null;
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     * @param  array<string, mixed>  $attributes
     */
    private function create(Game $game, PuzzleSource $source, string $key, array $content, array $solution, array $attributes): void
    {
        Puzzle::query()->create([
            'game' => $game, 'source' => $source, 'label' => $key, 'content' => $content, 'solution' => $solution,
            'published_at' => now(), ...$attributes,
        ]);
    }

    /**
     * Creates or updates the pack's scopes by slug. A scope that left the pack is kept: a round set may reference it.
     *
     * @param  list<array<string, mixed>>  $scopes
     */
    private function scopes(array $scopes, SyncReport $report): void
    {
        $existing = Scope::query()->whereIn('slug', array_column($scopes, 'slug'))->lockForUpdate()->get()->keyBy('slug');
        foreach ($scopes as $item) {
            $attributes = [
                'name' => $item['name'],
                'kind' => ScopeKind::from($item['kind']),
                'entity_id' => $this->answers[$item['entity']]['entity_id'],
                'from_year' => $item['from_year'] ?? null,
                'to_year' => $item['to_year'] ?? null,
            ];
            $scope = $existing->get($item['slug']);
            if ($scope === null) {
                Scope::query()->create(['slug' => $item['slug'], ...$attributes]);
                $report->add('scopes', SyncReport::CREATED);

                continue;
            }

            $scope->fill($attributes);
            if ($scope->isDirty()) {
                $scope->save();
                $report->add('scopes', SyncReport::UPDATED);
            } else {
                $report->add('scopes', SyncReport::UNCHANGED);
            }
        }
    }

    /**
     * @param  list<string>  $words
     */
    private function words(array $words, SyncReport $report): void
    {
        $existing = LexiconWord::query()->whereIn('word', $words)->get()->keyBy('word');
        foreach ($words as $word) {
            $row = $existing->get($word);
            if ($row === null) {
                LexiconWord::query()->create(['word' => $word, 'display' => $word, 'length' => mb_strlen($word), 'source' => LexiconSource::Seed, 'enabled' => true]);
                $report->add('words', SyncReport::CREATED);
            } elseif ($row->source === LexiconSource::Entity) {
                $report->add('words', $row->enabled ? SyncReport::UPDATED : SyncReport::ENABLED);
                $row->update(['display' => $word, 'source' => LexiconSource::Seed, 'entity_id' => null, 'enabled' => true]);
            } elseif (! $row->enabled) {
                $row->update(['enabled' => true, 'source' => LexiconSource::Seed]);
                $report->add('words', SyncReport::ENABLED);
            } else {
                $report->add('words', SyncReport::UNCHANGED);
            }
        }

        $disabled = LexiconWord::query()->where('source', LexiconSource::Seed)->where('enabled', true)
            ->whereNotIn('word', $words)->pluck('id')->all();
        if ($disabled !== []) {
            LexiconWord::query()->whereKey($disabled)->update(['enabled' => false]);
            $report->add('words', SyncReport::DISABLED, count($disabled));
        }
    }
}
