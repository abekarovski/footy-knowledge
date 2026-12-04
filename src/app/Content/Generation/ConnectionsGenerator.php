<?php

namespace App\Content\Generation;

use App\Content\SyncReport;
use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Models\Puzzle;
use App\Puzzles\ConnectionsSchema;
use App\Puzzles\PuzzleLockedException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Builds the generated Connections puzzles (source generated) from the catalogue tables, idempotently, in one
 * transaction (a dry run rolls it back), run again from the start after a deadlock. Asks no server. Run by db:seed
 * (ConnectionsGeneratorSeeder) after the syncs, and by content:generate-connections.
 *
 * A puzzle is known by its label, "<category>:<hash of its pair keys>" (a winners puzzle hashes its competition's QID
 * too): the same pairs are the same puzzle, whatever their texts. Like ContentSync, it never changes the content or
 * solution of a puzzle a round used (the change is a new row that supersedes it, and the old one is retired), changes
 * difficulty, category, context and facts_as_of in place, retires what it no longer makes, deletes nothing, writes
 * nothing for a puzzle already in line, and never reads or writes a puzzle of another source.
 *
 * Settings: config content.connections (min_sitelinks, per_category, per_competition, difficulty).
 *
 * @phpstan-type Wanted array{category: PuzzleCategory, context_id: int|null, title: string, pairs: list<Pair>, facts_as_of: string|null}
 */
class ConnectionsGenerator
{
    /** Attempts of the transaction, for the deadlocks a game start can cause (see ContentSync). */
    private const int ATTEMPTS = 3;

    /**
     * The categories whose facts change over time: their puzzles say as of when they hold.
     *
     * @var list<PuzzleCategory>
     */
    private const array DATED = [PuzzleCategory::ClubStadium, PuzzleCategory::PlayerClub];

    public function __construct(private readonly ConnectionsPool $pool, private readonly PairComposer $composer) {}

    /** The report has one section per category; its notes say what could not be made. */
    public function run(bool $dryRun = false): SyncReport
    {
        // A dry run throws this sentinel at the end of the transaction, so DB::transaction() rolls it back; it is
        // caught by identity below.
        $dryRunRollback = new LogicException('Connections generation dry run: roll back');
        $report = null;
        try {
            return DB::transaction(function () use ($dryRun, $dryRunRollback, &$report): SyncReport {
                $report = new SyncReport(array_column(PuzzleCategory::cases(), 'value'));
                $this->store($this->wanted($report), $report);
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
     * Every puzzle the catalogue gives now, by label.
     *
     * @return array<string, Wanted>
     */
    private function wanted(SyncReport $report): array
    {
        $min = (int) config('content.connections.min_sitelinks');
        $factsAsOf = $this->factsAsOf();
        if ($factsAsOf === null) {
            $report->note(implode(', ', array_column(self::DATED, 'value')).': no spell has a retrieved_at, so facts_as_of is unknown: no puzzle');
        }

        $wanted = [];
        foreach (PuzzleCategory::cases() as $category) {
            if ($category === PuzzleCategory::WinnerYear) {
                $wanted += $this->wantedWinners($min, $report);

                continue;
            }
            $dated = in_array($category, self::DATED, true);
            if ($dated && $factsAsOf === null) {
                continue;
            }

            $target = (int) config('content.connections.per_category');
            $puzzles = $this->composer->compose($this->pool->pairs($category, $min), "connections:{$category->value}", $target);
            if (count($puzzles) < $target) {
                $report->note("{$category->value}: ".count($puzzles)." of $target puzzles");
            }
            foreach ($puzzles as $pairs) {
                $wanted[$this->label($category, $pairs)] = [
                    'category' => $category, 'context_id' => null, 'title' => $category->title(), 'pairs' => $pairs,
                    'facts_as_of' => $dated ? $factsAsOf : null,
                ];
            }
        }

        return $wanted;
    }

    /**
     * The winners puzzles, per competition; one with fewer distinct winners than a puzzle has pairs gives none.
     *
     * @return array<string, Wanted>
     */
    private function wantedWinners(int $min, SyncReport $report): array
    {
        $category = PuzzleCategory::WinnerYear;
        $target = (int) config('content.connections.per_competition');
        $size = ConnectionsSchema::PAIRS;

        $wanted = [];
        foreach ($this->pool->winners($min) as $competition) {
            $winners = count(array_unique(array_map(fn (Pair $pair) => $pair->left['entity_id'], $competition['pairs'])));
            if ($winners < $size) {
                $report->note("{$category->value}: {$competition['name']} has $winners distinct winners, $size needed: no puzzle");

                continue;
            }

            $puzzles = $this->composer->compose($competition['pairs'], "connections:{$category->value}:{$competition['qid']}", $target);
            if (count($puzzles) < $target) {
                $report->note("{$category->value}: ".count($puzzles)." of $target puzzles for {$competition['name']}");
            }
            foreach ($puzzles as $pairs) {
                $wanted[$this->label($category, $pairs, $competition['qid'])] = [
                    'category' => $category, 'context_id' => $competition['id'],
                    'title' => $category->title($competition['name'], $competition['international']), 'pairs' => $pairs,
                    'facts_as_of' => null,
                ];
            }
        }

        return $wanted;
    }

    /** The day the newest spell was fetched: what the facts that change over time hold as of. */
    private function factsAsOf(): ?string
    {
        $newest = DB::table('spells')->max('retrieved_at');

        return $newest === null ? null : mb_substr((string) $newest, 0, 10);
    }

    /**
     * @param  list<Pair>  $pairs
     */
    private function label(PuzzleCategory $category, array $pairs, ?string $competition = null): string
    {
        $keys = array_map(fn (Pair $pair) => $pair->key, $pairs);
        sort($keys, SORT_STRING);
        if ($competition !== null) {
            array_unshift($keys, $competition);
        }

        return "{$category->value}:".mb_substr(hash('sha256', implode("\n", $keys)), 0, 12);
    }

    /**
     * Brings the stored generated puzzles in line with the wanted ones.
     *
     * @param  array<string, Wanted>  $wanted
     */
    private function store(array $wanted, SyncReport $report): void
    {
        // The row locks make a game that picked one of them wait with its round_puzzles insert until the commit.
        $stored = Puzzle::query()->where('game', Game::Connections)->where('source', PuzzleSource::Generated)
            ->where('status', '!=', PuzzleStatus::Retired)->orderByDesc('id')->lockForUpdate()->get();
        // The newest row of a label is the current one.
        $current = $stored->unique('label')->keyBy('label');

        $kept = [];
        foreach ($wanted as $label => $puzzle) {
            $existing = $current->get($label);
            if ($existing !== null) {
                $kept[] = $existing->id;
            }
            $report->add($puzzle['category']->value, $this->puzzle($label, $puzzle, $existing));
        }

        // Selected from what was read, so an unchanged catalogue sends no UPDATE at all.
        $gone = $stored->whereNotIn('id', $kept);
        if ($gone->isNotEmpty()) {
            Puzzle::query()->whereKey($gone->modelKeys())->update(['status' => PuzzleStatus::Retired]);
            foreach ($gone as $puzzle) {
                $report->add((string) $puzzle->category?->value, SyncReport::RETIRED);
            }
        }
    }

    /**
     * Creates, updates or supersedes one puzzle; returns the SyncReport action.
     *
     * @param  Wanted  $wanted
     */
    private function puzzle(string $label, array $wanted, ?Puzzle $current): string
    {
        $content = ['title' => $wanted['title']];
        $solution = ['pairs' => array_map(fn (Pair $pair) => ['left' => $pair->left, 'right' => $pair->right], $wanted['pairs'])];
        $metadata = [
            'status' => PuzzleStatus::Published,
            'difficulty' => Difficulty::of(
                array_map(fn (Pair $pair) => $pair->score, $wanted['pairs']),
                array_values(array_map(intval(...), (array) config('content.connections.difficulty'))),
            ),
            'category' => $wanted['category'],
            'context_id' => $wanted['context_id'],
            'facts_as_of' => $wanted['facts_as_of'],
        ];

        if ($current === null) {
            $this->create($label, $content, $solution, $metadata);

            return SyncReport::CREATED;
        }

        $sameData = Puzzle::sameJson($current->content, $content) && Puzzle::sameJson($current->solution, $solution);
        if ($sameData && $current->status === $metadata['status'] && $current->difficulty === $metadata['difficulty']
            && $current->category === $metadata['category'] && $current->context_id === $metadata['context_id']
            && $current->facts_as_of?->format('Y-m-d') === $metadata['facts_as_of']) {
            return SyncReport::UNCHANGED;
        }

        // A locking read: a plain one misses a round committed after the transaction began.
        if ($sameData || $current->roundPuzzles()->sharedLock()->value('id') === null) {
            $current->fill($metadata);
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

        $this->create($label, $content, $solution, [...$metadata, 'supersedes_id' => $current->id]);
        $current->update(['status' => PuzzleStatus::Retired]);

        return SyncReport::SUPERSEDED;
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     * @param  array<string, mixed>  $attributes
     */
    private function create(string $label, array $content, array $solution, array $attributes): void
    {
        Puzzle::query()->create([
            'game' => Game::Connections, 'source' => PuzzleSource::Generated, 'label' => $label, 'content' => $content,
            'solution' => $solution, 'published_at' => now(), ...$attributes,
        ]);
    }
}
