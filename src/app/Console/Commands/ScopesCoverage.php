<?php

namespace App\Console\Commands;

use App\Enums\PuzzleStatus;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use App\Models\Scope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A report: the published puzzles of each scope (puzzle_scopes) per game, for every game whose round uses puzzles
 * (Round::puzzlesNeeded() > 0, so never Longest Word), then every scope and game below what one round needs. Scopes
 * by slug, games in play order. Always exits SUCCESS: a scope below the minimum is a content gap, not a failure.
 */
#[Signature('scopes:coverage')]
#[Description('Count the published puzzles per scope and game, and list the ones below what one round needs')]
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

        return self::SUCCESS;
    }
}
