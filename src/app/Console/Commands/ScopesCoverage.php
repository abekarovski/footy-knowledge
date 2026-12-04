<?php

namespace App\Console\Commands;

use App\Enums\PuzzleStatus;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use App\Models\Scope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A report: the published puzzles of each scope (puzzle_scopes) per game, for every game whose round uses puzzles
 * (Round::puzzlesNeeded() > 0, so never Longest Word), then every scope and game below what one round needs, then
 * the puzzles per difficulty (1, 2, 3 and none) of every scope and game with a published puzzle. Scopes by slug,
 * games in play order. Always exits SUCCESS: a scope below the minimum is a content gap, not a failure.
 */
#[Signature('scopes:coverage')]
#[Description('Count the published puzzles per scope, game and difficulty, and list those below what a round needs')]
class ScopesCoverage extends Command
{
    public function handle(): int
    {
        $handlers = array_values(array_filter(Rounds::all(), fn (Round $handler) => $handler->puzzlesNeeded() > 0));
        $scopes = Scope::query()->orderBy('slug')->get();
        // "scope id|game" to the published puzzles per difficulty, 'none' for a puzzle without one.
        $counts = DB::table('puzzle_scopes')
            ->join('puzzles', 'puzzles.id', '=', 'puzzle_scopes.puzzle_id')
            ->where('puzzles.status', PuzzleStatus::Published->value)
            ->groupBy('puzzle_scopes.scope_id', 'puzzles.game', 'puzzles.difficulty')
            ->selectRaw('puzzle_scopes.scope_id, puzzles.game, puzzles.difficulty, count(*) as published')
            ->get()
            ->groupBy(fn (object $row) => "{$row->scope_id}|{$row->game}")
            ->map(fn (Collection $rows) => $rows->mapWithKeys(
                fn (object $row) => [$row->difficulty ?? 'none' => (int) $row->published],
            ));

        if ($scopes->isEmpty()) {
            $this->line('No scopes.');
        }

        $below = [];
        $byDifficulty = [];
        foreach ($scopes as $scope) {
            foreach ($handlers as $handler) {
                $game = $handler->game()->value;
                $levels = $counts->get("{$scope->id}|{$game}");
                $published = (int) $levels?->sum();
                $minimum = $handler->puzzlesNeeded();
                $this->line("{$scope->slug} {$game}: {$published} published, minimum {$minimum}");
                if ($published < $minimum) {
                    $below[] = "{$scope->slug} {$game}: {$published} of {$minimum}";
                }
                if ($levels !== null) {
                    $byDifficulty[] = sprintf(
                        '%s %s: 1: %d, 2: %d, 3: %d, none: %d',
                        $scope->slug,
                        $game,
                        $levels->get(1, 0),
                        $levels->get(2, 0),
                        $levels->get(3, 0),
                        $levels->get('none', 0),
                    );
                }
            }
        }

        $this->listing('Below the minimum', $below);
        $this->listing('By difficulty (published)', $byDifficulty);

        return self::SUCCESS;
    }

    /**
     * "<title>:" with the lines indented below it, or "<title>: none".
     *
     * @param  list<string>  $lines
     */
    private function listing(string $title, array $lines): void
    {
        if ($lines === []) {
            $this->line("$title: none");

            return;
        }

        $this->line("$title:");
        foreach ($lines as $line) {
            $this->line("  $line");
        }
    }
}
