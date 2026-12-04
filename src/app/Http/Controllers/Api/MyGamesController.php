<?php

namespace App\Http\Controllers\Api;

use App\Game\Rounds\Rounds;
use App\Http\Controllers\Controller;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The player's finished matches, newest first, 10 a page, with the score and the maximum of each round. */
class MyGamesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $handlers = Rounds::all();

        $page = $user->plays()
            ->with('playRounds.round:id,game,payload')
            ->whereNotNull('finished_at')
            ->matches()
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->paginate(10)
            ->through(function (Play $play) use ($handlers) {
                $scores = [];
                $maxima = [];
                foreach ($handlers as $handler) {
                    /** @var PlayRound|null $round */
                    $round = $play->playRounds->first(fn (PlayRound $r) => $r->round->game === $handler->game());
                    $scores[$handler->key()] = $round->score ?? 0;
                    $maxima[$handler->key()] = $round !== null ? $handler->maxFor($round) : $handler->max();
                }

                return [
                    'id' => $play->id,
                    'score' => $play->total_score,
                    'max' => Rounds::maxOf($play),
                    'finished_at' => $play->finished_at?->toIso8601String(),
                    'rounds' => $scores,
                    'rounds_max' => $maxima,
                ];
            });

        return response()->json($page);
    }
}
