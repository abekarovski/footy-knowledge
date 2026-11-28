<?php

namespace App\Http\Controllers\Api;

use App\Game\GameService;
use App\Game\GameStatus;
use App\Http\Controllers\Controller;
use App\Models\Game;
use Illuminate\Http\JsonResponse;

class LeaderboardController extends Controller
{
    private const int SIZE = 20;

    public function __invoke(GameService $games): JsonResponse
    {
        $max = $games->maxTotal();
        $rows = Game::query()
            ->with('user:id,name')
            ->where('status', GameStatus::Finished)
            ->orderByDesc('total_score')
            ->orderBy('finished_at')
            ->limit(self::SIZE)
            ->get()
            ->values()
            ->map(fn (Game $game, int $i) => [
                'rank' => $i + 1,
                'game_id' => $game->id,
                'name' => $game->user->name,
                'score' => $game->total_score,
                'max' => $max,
                'finished_at' => $game->finished_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }
}
