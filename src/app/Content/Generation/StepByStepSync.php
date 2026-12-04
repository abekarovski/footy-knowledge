<?php

namespace App\Content\Generation;

use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Models\Entity;
use App\Models\Puzzle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Brings the generated Step by Step puzzles in line with a generated file without errors, idempotently, in one
 * transaction (a dry run rolls it back). A puzzle is matched by (game, source generated, label = key): a new or changed
 * item goes through ContentSync::puzzle() (a played puzzle's changed content or solution is a new row that supersedes
 * it), an unchanged one is not touched, and a puzzle whose key left the file is retired, never deleted. Pack puzzles,
 * other sources and other games are never touched.
 */
final class StepByStepSync
{
    /** The section of the report. */
    public const string SECTION = 'step_by_step_generated';

    /** Attempts of the sync transaction, for the same deadlock with a starting game as ContentSync's. */
    private const int ATTEMPTS = 3;

    /** Entities per query of entityIds(). */
    private const int QID_CHUNK = 1000;

    public function __construct(private readonly ContentSync $sync) {}

    /**
     * Runs StepByStepFile::checkDatabase() on a file without errors first (nothing again when the caller already did).
     *
     * @throws InvalidArgumentException when the file has errors
     */
    public function run(StepByStepFile $file, bool $dryRun = false): SyncReport
    {
        $errors = $file->errors() ?: $file->checkDatabase();
        if ($errors !== []) {
            throw new InvalidArgumentException("The generated puzzles have errors:\n".implode("\n", $errors));
        }

        // As in ContentSync: a dry run throws this sentinel at the end of the transaction to roll it back.
        $dryRunRollback = new LogicException('Generated Step by Step sync dry run: roll back');
        $report = null;
        try {
            return DB::transaction(function () use ($file, $dryRun, $dryRunRollback, &$report): SyncReport {
                // Every attempt starts over: a retry runs against the rolled back database.
                $report = new SyncReport([self::SECTION]);
                $this->puzzles($file->items(), $report);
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
     * @param  list<array<string, mixed>>  $items
     */
    private function puzzles(array $items, SyncReport $report): void
    {
        $ids = $this->entityIds($items);
        // Read once, so an unchanged item costs no query and locks no row. Labels are compared in PHP, case-sensitively.
        $stored = $this->live()->orderBy('id')->get()->keyBy('label');
        foreach ($items as $item) {
            // Content and solution in the shape ContentSync gives a pack item's.
            $content = ['steps' => array_column($item['steps'], 'text')];
            $solution = ['answer' => ['text' => $item['name'], 'entity_id' => $ids[$item['answer']]], 'extra_aliases' => $item['extra_aliases']];
            $tags = array_map(fn (string $qid) => $ids[$qid], $item['tags']);
            sort($tags);
            $meta = ['difficulty' => $item['difficulty'], 'tags' => $tags];

            $puzzle = $stored->get($item['key']);
            $report->add(self::SECTION, $puzzle !== null && $this->same($puzzle, $content, $solution, $meta)
                ? SyncReport::UNCHANGED
                : $this->sync->puzzle(Game::StepByStep, $item['key'], $content, $solution, null, null, $meta, PuzzleSource::Generated));
        }

        // Selected first, so an unchanged file sends no UPDATE at all.
        $keys = array_flip(array_column($items, 'key'));
        $retired = $this->live()->pluck('label', 'id')
            ->reject(fn (?string $label) => $label !== null && isset($keys[$label]))
            ->keys()->all();
        if ($retired !== []) {
            Puzzle::query()->whereKey($retired)->update(['status' => PuzzleStatus::Retired]);
            $report->add(self::SECTION, SyncReport::RETIRED, count($retired));
        }
    }

    /**
     * The generated Step by Step puzzles that are not retired.
     *
     * @return Builder<Puzzle>
     */
    private function live(): Builder
    {
        return Puzzle::query()
            ->where('game', Game::StepByStep)
            ->where('source', PuzzleSource::Generated)
            ->where('status', '!=', PuzzleStatus::Retired);
    }

    /**
     * Whether the stored puzzle is published with exactly what the item says.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     * @param  array{difficulty: int, tags: list<int>}  $meta
     */
    private function same(Puzzle $puzzle, array $content, array $solution, array $meta): bool
    {
        return $puzzle->status === PuzzleStatus::Published
            && Puzzle::sameJson($puzzle->content, $content) && Puzzle::sameJson($puzzle->solution, $solution)
            && $puzzle->difficulty === $meta['difficulty'] && $puzzle->tags === $meta['tags'];
    }

    /**
     * The entity id of every answer and tag, by QID; checkDatabase() found them all.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, int>
     */
    private function entityIds(array $items): array
    {
        $qids = [];
        foreach ($items as $item) {
            foreach ([$item['answer'], ...$item['tags']] as $qid) {
                $qids[$qid] = true;
            }
        }

        $ids = [];
        foreach (array_chunk(array_keys($qids), self::QID_CHUNK) as $chunk) {
            $ids += Entity::query()->whereIn('wikidata_qid', $chunk)->pluck('id', 'wikidata_qid')->all();
        }

        return $ids;
    }
}
