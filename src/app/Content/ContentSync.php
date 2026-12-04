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
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Brings the database in line with a valid content pack, idempotently, in one transaction (a dry run rolls it
 * back), run again from the start after a deadlock (ATTEMPTS). Entities are matched by QID (EntityWriter::syncByQid), puzzles by (game, source seed, label = key, compared
 * case-sensitively), the current one being the newest row. A puzzle a round used keeps its content and solution: a change to them is a
 * new row that supersedes it, and it is retired. Its context (puzzles.context_id), difficulty, tags, facts_as_of and,
 * on a Connections puzzle, its category are metadata and change in place.
 * Seeded puzzles and words that left the pack are retired or disabled, never deleted; other sources are never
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

    /** @var array<string, array{text: string, entity_id: int}> answer objects by QID */
    private array $answers = [];

    public function __construct(private readonly EntityWriter $writer) {}

    /**
     * Runs ContentPack::checkDatabase() on the pack first.
     *
     * @throws InvalidArgumentException when the pack has errors
     */
    public function run(ContentPack $pack, bool $dryRun = false): SyncReport
    {
        $pack->checkDatabase();
        if ($pack->errors() !== []) {
            throw new InvalidArgumentException("The content pack has errors:\n".implode("\n", $pack->errors()));
        }

        // A dry run throws this sentinel at the end of the transaction, so DB::transaction() rolls it back; it is
        // caught by identity below. It is no concurrency error, so it is never retried.
        $dryRunRollback = new LogicException('Content sync dry run: roll back');
        $report = null;
        try {
            return DB::transaction(function () use ($pack, $dryRun, $dryRunRollback, &$report): SyncReport {
                // Every attempt starts over: a retry runs against the rolled back database.
                $report = new SyncReport;
                $this->answers = [];
                $this->entities($pack, $report);
                $this->puzzles('quickfire', array_map($this->quickfire(...), $pack->quickfire()), $report);
                $this->puzzles('connections', array_map($this->connections(...), $pack->connections()), $report);
                $this->puzzles('step_by_step', array_map($this->stepByStep(...), $pack->stepByStep()), $report);
                $this->puzzles('associations', array_map($this->associations(...), $pack->associations()), $report);
                $this->words($pack->words(), $report);
                $this->scopes($pack->scopes(), $report);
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

    /**
     * Creates, updates or supersedes the puzzle of $source labelled $key; returns the SyncReport action. Only content
     * and solution are frozen on a played puzzle: facts_as_of, the context, the difficulty, the tags and the category
     * are updated in place. Run it inside a transaction (it locks the row); it needs nothing run() sets up.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     * @param  list<string>|null  $tags
     */
    public function puzzle(Game $game, string $key, array $content, array $solution, ?string $factsAsOf, ?int $contextId, ?int $difficulty, ?array $tags, ?PuzzleCategory $category = null, PuzzleSource $source = PuzzleSource::Seed): string
    {
        // The query narrows by label; the exact, case-sensitive match is made here (see puzzles()). The row lock
        // makes a game that picked the puzzle wait with its round_puzzles insert (the foreign key check takes a
        // shared lock on this row) until the sync commits.
        $current = Puzzle::query()->where('game', $game)->where('source', $source)->where('label', $key)
            ->orderByDesc('id')->lockForUpdate()->get()
            ->first(fn (Puzzle $puzzle) => $puzzle->label === $key);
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
        $content = [];
        $solution = [];
        foreach ($item['columns'] as $i => $column) {
            $key = AssociationsSchema::KEYS[$i];
            $content[] = ['key' => $key, 'clues' => $column['clues']];
            $solution[] = ['key' => $key, 'answer' => $this->answers[$column['answer']], 'extra_aliases' => $column['extra_aliases'] ?? []];
        }
        $final = [
            'text' => $item['final']['text'],
            'accept' => $item['final']['accept'] ?? [],
            'keyword_groups' => $item['final']['keyword_groups'] ?? [],
        ];

        return [
            $item['key'], ['columns' => $content], ['columns' => $solution, 'final' => $final], $item['facts_as_of'] ?? null,
            $this->context($item['context'] ?? null), null, null, null,
        ];
    }

    /**
     * @param  list<array{string, array<string, mixed>, array<string, mixed>, ?string, ?int, ?int, ?list<string>, ?PuzzleCategory}>  $puzzles  key, content, solution, facts_as_of, context entity id, difficulty, tags, category (Connections only)
     */
    private function puzzles(string $section, array $puzzles, SyncReport $report): void
    {
        $game = self::GAMES[$section];
        foreach ($puzzles as [$key, $content, $solution, $factsAsOf, $contextId, $difficulty, $tags, $category]) {
            $report->add($section, $this->puzzle($game, $key, $content, $solution, $factsAsOf, $contextId, $difficulty, $tags, $category));
        }

        // Labels are compared in PHP: MySQL's collation would match the key "ajax" to the label "Ajax". Selected
        // first, so an unchanged pack sends no UPDATE at all.
        // Looked up by array key (exact, case-sensitive): Quickfire has thousands of items.
        $keys = array_flip(array_column($puzzles, 0));
        $retired = Puzzle::query()
            ->where('game', $game)
            ->where('source', PuzzleSource::Seed)
            ->where('status', '!=', PuzzleStatus::Retired)
            ->pluck('label', 'id')
            ->reject(fn (?string $label) => $label !== null && isset($keys[$label]))
            ->keys()->all();
        if ($retired !== []) {
            Puzzle::query()->whereKey($retired)->update(['status' => PuzzleStatus::Retired]);
            $report->add($section, SyncReport::RETIRED, count($retired));
        }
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
