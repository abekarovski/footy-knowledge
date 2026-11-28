<?php

namespace App\Http\Controllers\Api;

use App\Game\GameService;
use App\Game\GameStatus;
use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\GameRound;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyGamesController extends Controller
{
    public function __invoke(Request $request, GameService $games): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $max = $games->maxTotal();

        $page = $user->games()
            ->with('rounds:id,game_id,type,score')
            ->where('status', GameStatus::Finished)
            ->orderByDesc('finished_at')
            ->paginate(10)
            ->through(fn (Game $game) => [
                'id' => $game->id,
                'score' => $game->total_score,
                'max' => $max,
                'finished_at' => $game->finished_at?->toIso8601String(),
                'rounds' => $game->rounds->mapWithKeys(fn (GameRound $r) => [$r->type->value => $r->score]),
            ]);

        return response()->json($page);
    }
}
