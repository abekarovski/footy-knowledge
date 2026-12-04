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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * A report: the published puzzles of each scope (puzzle_scopes) per game, for every game whose round uses puzzles
 * (Round::puzzlesNeeded() > 0, so never Longest Word), then every scope and game below what one round needs, then
 * the published Step by Step puzzles per difficulty, all of them and those of each scope. Scopes by slug, games in
 * play order. Always exits SUCCESS: a scope below the minimum is a content gap, not a failure.
 */
#[Signature('scopes:coverage')]
#[Description('Count the published puzzles per scope and game, list the ones below what one round needs, and count Step by Step per difficulty')]
class ScopesCoverage extends Command
{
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
                if ($published < $minimum) {
                    $below[] = "{$scope->slug} {$game}: {$published} of {$minimum}";
                }
            }
        }

        if ($below === []) {
            $this->line('Below the minimum: none');
        } else {
            $this->line('Below the minimum:');
            foreach ($below as $line) {
                $this->line("  $line");
            }
        }

        $this->stepByStepDifficulty($scopes);

        return self::SUCCESS;
    }

    /**
     * The published Step by Step puzzles per difficulty (1 easy, 2 medium, 3 hard, null none): all of them, in a
     * scope or not, then one line per scope.
     *
     * @param  Collection<int, Scope>  $scopes  in the order of the lines
     */
    private function stepByStepDifficulty(Collection $scopes): void
    {
        $published = fn () => DB::table('puzzles')
            ->where('puzzles.game', Game::StepByStep->value)
            ->where('puzzles.status', PuzzleStatus::Published->value)
            ->groupBy('puzzles.difficulty')
            ->selectRaw('puzzles.difficulty, count(*) as published');
        $scoped = $published()
            ->join('puzzle_scopes', 'puzzle_scopes.puzzle_id', '=', 'puzzles.id')
            ->groupBy('puzzle_scopes.scope_id')
            ->addSelect('puzzle_scopes.scope_id')
            ->get()
            ->groupBy('scope_id');

        $this->line(Game::StepByStep->value.' by difficulty:');
        $this->difficultyLine('all', $published()->get());
        foreach ($scopes as $scope) {
            $this->difficultyLine($scope->slug, $scoped->get($scope->id, collect()));
        }
    }

    /**
     * @param  Collection<int, stdClass>  $rows  one per difficulty that has puzzles: difficulty, published
     */
    private function difficultyLine(string $label, Collection $rows): void
    {
        $count = fn (?int $difficulty): int => (int) $rows
            ->first(fn (object $row) => ($row->difficulty === null ? null : (int) $row->difficulty) === $difficulty)
            ?->published;

        $this->line("  {$label}: easy {$count(1)}, medium {$count(2)}, hard {$count(3)}, none {$count(null)}");
    }
}
