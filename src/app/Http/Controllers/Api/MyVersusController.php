<?php

namespace App\Http\Controllers\Api;

use App\Enums\DuelStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Versus\VersusHistoryRequest;
use App\Models\Duel;
use App\Models\User;
use App\Versus\Outcome;
use Illuminate\Http\JsonResponse;

/**
 * The player's finished battles (abandoned ones too), newest first, 10 a page. With `opponent`, only the battles
 * between the player and that player id, and the page links keep the filter; an unknown id lists none.
 */
class MyVersusController extends Controller
{
    public function __invoke(VersusHistoryRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $opponent = $request->opponent();

        $query = Duel::query()
            ->with(['challenger', 'opponent', 'roundSet.plays:id,round_set_id,user_id,total_score'])
            ->where('status', DuelStatus::Finished);
        if ($opponent === null) {
            $query->involving($user->id);
        } else {
            $query->betweenPlayers($user->id, $opponent);
        }

        $page = $query->orderByDesc('finished_at')->orderByDesc('id')->paginate(10);
        if ($opponent !== null) {
            $page->appends('opponent', (string) $opponent);
        }

        $page = $page->through(function (Duel $duel) use ($user) {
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
