<?php

namespace App\Http\Controllers\Api;

use App\Enums\DuelEndReason;
use App\Enums\DuelStatus;
use App\Http\Controllers\Controller;
use App\Models\Duel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Battles played, won, drawn and lost, and the points scored in them, over the player's finished battles. A forfeit
 * and a reconnect timeout are a loss for the player who left; an abandoned battle counts in none of them.
 */
class MeVersusStatsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $rows = Duel::query()
            ->join('plays', fn ($join) => $join->on('plays.round_set_id', '=', 'duels.round_set_id')->where('plays.user_id', '=', $user->id))
            ->where('duels.status', DuelStatus::Finished)
            ->where('duels.end_reason', '!=', DuelEndReason::Abandoned)
            ->involving($user->id)
            ->get([DB::raw('duels.winner_id as winner_id'), DB::raw('plays.total_score as total_score')]);

        $played = $rows->count();
        $won = $rows->where('winner_id', $user->id)->count();
        $drawn = $rows->whereNull('winner_id')->count();

        return response()->json([
            'played' => $played,
            'won' => $won,
            'drawn' => $drawn,
            'lost' => $played - $won - $drawn,
            'points' => (int) $rows->sum('total_score'),
        ]);
    }
}
