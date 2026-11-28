<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Http\Controllers\Controller;
use App\Models\Play;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The 20 best finished solo games, ties to the one finished first; `is_me` marks the caller's rows. */
class LeaderboardController extends Controller
{
    private const int SIZE = 20;

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $max = Rounds::maxTotal();
        $rows = Play::query()
            ->with('user:id,name')
            ->whereNotNull('finished_at')
            ->whereHas('roundSet', fn (Builder $q) => $q->where('kind', RoundSetKind::Solo))
            ->orderByDesc('total_score')
            ->orderBy('finished_at')
            ->orderBy('id')
            ->limit(self::SIZE)
            ->get()
            ->values()
            ->map(fn (Play $play, int $i) => [
                'rank' => $i + 1,
                'game_id' => $play->id,
                'name' => $play->user->name,
                'score' => $play->total_score,
                'max' => $max,
                'finished_at' => $play->finished_at?->toIso8601String(),
                'is_me' => $play->user_id === $user->id,
            ]);

        return response()->json(['data' => $rows]);
    }
}
