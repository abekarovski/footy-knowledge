<?php

namespace App\Content;

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\LexiconSource;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\LexiconWord;
use App\Models\Puzzle;
use App\Puzzles\AssociationsSchema;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Brings the database in line with a valid content pack, idempotently, in one transaction (a dry run rolls it
 * back). Entities are matched by QID (EntityWriter::syncByQid), puzzles by (game, source seed, label = key, compared
 * case-sensitively), the current one being the newest row. A puzzle a round used keeps its content and solution: a change to them is a
 * new row that supersedes it, and it is retired. Seeded puzzles and words that left the pack are retired or
 * disabled, never deleted; other sources are never touched.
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

    /** @var array<string, array{text: string, entity_id: int}> answer objects by QID */
    private array $answers = [];

    public function __construct(private readonly EntityWriter $writer) {}

    /**
     * @throws InvalidArgumentException when the pack has errors
     */
    public function run(ContentPack $pack, bool $dryRun = false): SyncReport
    {
        if ($pack->errors() !== []) {
            throw new InvalidArgumentException("The content pack has errors:\n".implode("\n", $pack->errors()));
        }

        $report = new SyncReport;
        $this->answers = [];
        DB::beginTransaction();
        try {
            $this->entities($pack, $report);
            $this->puzzles('quickfire', array_map($this->quickfire(...), $pack->quickfire()), $report);
            $this->puzzles('connections', array_map($this->connections(...), $pack->connections()), $report);
            $this->puzzles('step_by_step', array_map($this->stepByStep(...), $pack->stepByStep()), $report);
            $this->puzzles('associations', array_map($this->associations(...), $pack->associations()), $report);
            $this->words($pack->words(), $report);
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }
        $dryRun ? DB::rollBack() : DB::commit();

        return $report;
    }

    private function entities(ContentPack $pack, SyncReport $report): void
    {
        foreach ($pack->entities() as $item) {
            $kind = EntityKind::from($item['kind']);
            $aliases = array_map(fn (array $a) => ['alias' => (string) $a['alias'], 'type' => AliasType::from($a['type'])], $item['aliases'] ?? []);

            $before = Entity::query()->where('wikidata_qid', $item['qid'])->first()
                ?? Entity::query()->where('kind', $kind)->where('name', $item['name'])->whereNull('wikidata_qid')->orderBy('id')->first();
            $snapshot = $before === null ? null : $this->snapshot($before);

            $entity = $this->writer->syncByQid($kind, $item['qid'], $item['name'], $aliases);
            $this->answers[$item['qid']] = ['text' => $item['name'], 'entity_id' => $entity->id];

            $report->add('entities', match (true) {
                $snapshot === null => SyncReport::CREATED,
                $snapshot !== $this->snapshot($entity) => SyncReport::UPDATED,
                default => SyncReport::UNCHANGED,
            });
        }
    }

    /**
     * Name, QID and aliases of an entity as stored, to tell whether syncByQid() changed it.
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
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string}
     */
    private function quickfire(array $item): array
    {
        $answer = TextNormalizer::norm($item['answer']);
        $index = array_find_key($item['options'], fn (string $option) => TextNormalizer::norm($option) === $answer);

        return [$item['key'], ['question' => $item['question'], 'options' => $item['options']], ['answer_index' => $index], $item['facts_as_of'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string}
     */
    private function connections(array $item): array
    {
        $pairs = array_map(fn (array $pair) => ['left' => $this->answers[$pair['left']], 'right' => $this->answers[$pair['right']]], $item['pairs']);

        return [$item['key'], ['title' => $item['title']], ['pairs' => $pairs], $item['facts_as_of'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string}
     */
    private function stepByStep(array $item): array
    {
        return [
            $item['key'],
            ['steps' => array_column($item['steps'], 'text')],
            ['answer' => $this->answers[$item['answer']], 'extra_aliases' => $item['extra_aliases'] ?? []],
            $item['facts_as_of'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{string, array<string, mixed>, array<string, mixed>, ?string}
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

        return [$item['key'], ['columns' => $content], ['columns' => $solution, 'final' => $final], $item['facts_as_of'] ?? null];
    }

    /**
     * @param  list<array{string, array<string, mixed>, array<string, mixed>, ?string}>  $puzzles  key, content, solution, facts_as_of
     */
    private function puzzles(string $section, array $puzzles, SyncReport $report): void
    {
        $game = self::GAMES[$section];
        foreach ($puzzles as [$key, $content, $solution, $factsAsOf]) {
            $report->add($section, $this->puzzle($game, $key, $content, $solution, $factsAsOf));
        }

        // Labels are compared in PHP: MySQL's collation would match the key "ajax" to the label "Ajax". Selected
        // first, so an unchanged pack sends no UPDATE at all.
        $keys = array_column($puzzles, 0);
        $retired = Puzzle::query()
            ->where('game', $game)
            ->where('source', PuzzleSource::Seed)
            ->where('status', '!=', PuzzleStatus::Retired)
            ->pluck('label', 'id')
            ->reject(fn (?string $label) => $label !== null && in_array($label, $keys, true))
            ->keys()->all();
        if ($retired !== []) {
            Puzzle::query()->whereKey($retired)->update(['status' => PuzzleStatus::Retired]);
            $report->add($section, SyncReport::RETIRED, count($retired));
        }
    }

    /**
     * Creates, updates or supersedes one puzzle; returns the SyncReport action.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     */
    private function puzzle(Game $game, string $key, array $content, array $solution, ?string $factsAsOf): string
    {
        // The query narrows by label; the exact, case-sensitive match is made here (see puzzles()).
        $current = Puzzle::query()->where('game', $game)->where('source', PuzzleSource::Seed)->where('label', $key)
            ->orderByDesc('id')->lockForUpdate()->get()
            ->first(fn (Puzzle $puzzle) => $puzzle->label === $key);
        $published = ['status' => PuzzleStatus::Published, 'facts_as_of' => $factsAsOf];

        if ($current === null) {
            $this->create($game, $key, $content, $solution, $published);

            return SyncReport::CREATED;
        }

        $sameData = Puzzle::sameJson($current->content, $content) && Puzzle::sameJson($current->solution, $solution);
        if ($sameData && $current->status === PuzzleStatus::Published && $current->facts_as_of?->format('Y-m-d') === $factsAsOf) {
            return SyncReport::UNCHANGED;
        }

        if ($sameData || ! $current->roundPuzzles()->exists()) {
            $current->fill($published);
            $current->published_at ??= now()->toImmutable();
            if (! $sameData) {
                $current->fill(['content' => $content, 'solution' => $solution]);
            }
            $current->save();

            return SyncReport::UPDATED;
        }

        $this->create($game, $key, $content, $solution, [...$published, 'supersedes_id' => $current->id]);
        $current->update(['status' => PuzzleStatus::Retired]);

        return SyncReport::SUPERSEDED;
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     * @param  array<string, mixed>  $attributes
     */
    private function create(Game $game, string $key, array $content, array $solution, array $attributes): void
    {
        Puzzle::query()->create([
            'game' => $game, 'source' => PuzzleSource::Seed, 'label' => $key, 'content' => $content, 'solution' => $solution,
            'published_at' => now(), ...$attributes,
        ]);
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
            } elseif (! $row->enabled) {
                $row->update(['enabled' => true]);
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
