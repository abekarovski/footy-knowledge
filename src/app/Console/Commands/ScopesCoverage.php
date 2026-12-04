<?php

namespace App\Console\Commands;

use App\Enums\Game;
use App\Enums\PuzzleStatus;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use App\Models\Scope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A report: the published puzzles of each scope (puzzle_scopes) per game, for every game whose round uses puzzles
 * (Round::puzzlesNeeded() > 0, so never Longest Word), with those of a game whose puzzles carry a difficulty (Quickfire,
 * Step by Step, Associations) also per difficulty (unrated: none set), for each scope and then for all of them, the
 * pool of an unscoped round; last every scope and game below what one round needs. Scopes by slug, games in play order.
 * Always exits SUCCESS: a scope below the minimum is a content gap, not a failure.
 */
#[Signature('scopes:coverage')]
#[Description('Count the published puzzles per scope and game (Quickfire, Step by Step and Associations per difficulty too), and list the ones below what one round needs')]
class ScopesCoverage extends Command
{
    /** puzzles.difficulty by the name the report gives it. */
    private const DIFFICULTIES = ['easy' => 1, 'medium' => 2, 'hard' => 3];

    /** The games whose puzzles carry a difficulty, in play order. */
    private const RATED = [Game::Quickfire, Game::StepByStep, Game::Associations];

    public function handle(): int
    {
        $handlers = array_values(array_filter(Rounds::all(), fn (Round $handler) => $handler->puzzlesNeeded() > 0));
        $scopes = Scope::query()->orderBy('slug')->get();
        $counts = DB::table('puzzle_scopes')
            ->join('puzzles', 'puzzles.id', '=', 'puzzle_scopes.puzzle_id')
            ->where('puzzles.status', PuzzleStatus::Published->value)
            ->groupBy('puzzle_scopes.scope_id', 'puzzles.game')
            ->selectRaw('puzzle_scopes.scope_id, puzzles.game, count(*) as published')
            ->get()
            ->mapWithKeys(fn (object $row) => ["{$row->scope_id}|{$row->game}" => (int) $row->published]);

        if ($scopes->isEmpty()) {
            $this->line('No scopes.');
        }

        $below = [];
        foreach ($scopes as $scope) {
            foreach ($handlers as $handler) {
                $game = $handler->game()->value;
                $published = $counts->get("{$scope->id}|{$game}", 0);
                $minimum = $handler->puzzlesNeeded();
                $this->line("{$scope->slug} {$game}: {$published} published, minimum {$minimum}");
                if (in_array($handler->game(), self::RATED, true)) {
                    $this->difficultyLine($scope->slug, $handler->game(), DB::table('puzzle_scopes')
                        ->join('puzzles', 'puzzles.id', '=', 'puzzle_scopes.puzzle_id')
                        ->where('puzzle_scopes.scope_id', $scope->id));
                }
                if ($published < $minimum) {
                    $below[] = "{$scope->slug} {$game}: {$published} of {$minimum}";
                }
            }
        }

        foreach (self::RATED as $game) {
            $this->difficultyLine('all', $game, DB::table('puzzles'));
        }

        if ($below === []) {
            $this->line('Below the minimum: none');
        } else {
            $this->line('Below the minimum:');
            foreach ($below as $line) {
                $this->line("  $line");
            }
        }

        return self::SUCCESS;
    }

    /** Prints how many of the published puzzles of $game in $puzzles (a query that includes the table) have each difficulty. */
    private function difficultyLine(string $label, Game $game, Builder $puzzles): void
    {
        $counts = $puzzles
            ->where('puzzles.game', $game->value)
            ->where('puzzles.status', PuzzleStatus::Published->value)
            ->groupBy('puzzles.difficulty')
            ->selectRaw('puzzles.difficulty, count(*) as published')
            ->get()
            // A null difficulty gets the key ''.
            ->mapWithKeys(fn (object $row) => [(string) $row->difficulty => (int) $row->published]);

        $parts = [];
        foreach (self::DIFFICULTIES as $name => $difficulty) {
            $parts[] = "{$name} {$counts->get((string) $difficulty, 0)}";
        }
        $parts[] = "unrated {$counts->get('', 0)}";

        $this->line("{$label} {$game->value} by difficulty: ".implode(', ', $parts));
    }
}
