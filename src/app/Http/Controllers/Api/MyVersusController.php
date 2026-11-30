<?php

namespace App\Http\Controllers\Api;

use App\Enums\DuelStatus;
use App\Http\Controllers\Controller;
use App\Models\Duel;
use App\Models\User;
use App\Versus\Outcome;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The player's finished battles (abandoned ones too), newest first, 10 a page. */
class MyVersusController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $page = Duel::query()
            ->with(['challenger', 'opponent', 'roundSet.plays:id,round_set_id,user_id,total_score'])
            ->where('status', DuelStatus::Finished)
            ->involving($user->id)
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->paginate(10)
            ->through(function (Duel $duel) use ($user) {
                $otherId = $duel->otherPlayer($user->id);
                $other = $duel->challenger_id === $otherId ? $duel->challenger : $duel->opponent;
                $totals = $duel->roundSet->plays->pluck('total_score', 'user_id');

                return [
                    'id' => $duel->id,
                    'opponent' => ['id' => $other->id, 'name' => $other->name],
                    'my_total' => (int) ($totals[$user->id] ?? 0),
                    'opponent_total' => (int) ($totals[$otherId] ?? 0),
                    'outcome' => Outcome::for($duel, $user->id)->value,
                    'reason' => $duel->end_reason?->value,
                    'finished_at' => $duel->finished_at?->toIso8601String(),
                ];
            });

        return response()->json($page);
    }
}
