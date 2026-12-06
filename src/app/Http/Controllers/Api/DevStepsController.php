<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Http\Controllers\Controller;
use App\Models\Play;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Local only (404 anywhere else, the servers run staging or production): the pack key and the first clue of the Step
 * by Step puzzle of the caller's newest plays, so a browser test can tell puzzles that share a first clue apart. With
 * `dev/connections` an exception to the rule that no answer reaches the browser before it is revealed: the key names
 * the puzzle.
 */
class DevStepsController extends Controller
{
    /** How many plays the answer holds. */
    private const int PLAYS = 10;

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(app()->isLocal(), 404);

        /** @var User $user */
        $user = $request->user();
        $steps = fn (Builder|Relation $query) => $query->where('game', Game::StepByStep);

        $plays = Play::query()
            ->where('user_id', $user->id)
            ->whereHas('roundSet.rounds', $steps)
            ->with(['roundSet.rounds' => $steps, 'roundSet.rounds.roundPuzzles.puzzle'])
            ->orderByDesc('id')
            ->limit(self::PLAYS)
            ->get();

        return response()->json(['data' => $plays->map(function (Play $play) {
            $puzzle = $play->roundSet->rounds->firstOrFail()->roundPuzzles->firstOrFail()->puzzle;

            return [
                'game_id' => $play->id,
                'key' => $puzzle->label,
                'clue' => $puzzle->content['steps'][0],
            ];
        })->all()]);
    }
}
