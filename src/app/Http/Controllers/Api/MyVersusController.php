<?php

namespace App\Http\Controllers\Api;

use App\Enums\DuelStatus;
use App\Game\Rounds\Rounds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Versus\VersusHistoryRequest;
use App\Models\Duel;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\User;
use App\Versus\Outcome;
use Illuminate\Http\JsonResponse;

/**
 * The player's finished battles (abandoned ones too), newest first, 10 a page, with the player's own score of each
 * round and the round maxima, the same values as the battle page's. With `opponent`, only the battles between the
 * player and that player id, and the page links keep the filter; an unknown id lists none. Of a round only the game
 * and the score are read, never a state, payload or secret.
 */
class MyVersusController extends Controller
{
    public function __invoke(VersusHistoryRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $opponent = $request->opponent();
        $handlers = Rounds::all();

        $query = Duel::query()
            ->with([
                'challenger', 'opponent', 'roundSet.plays:id,round_set_id,user_id,total_score',
                'roundSet.plays.playRounds:id,play_id,round_id,score', 'roundSet.plays.playRounds.round:id,game',
            ])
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

        $page = $page->through(function (Duel $duel) use ($user, $handlers) {
            $otherId = $duel->otherPlayer($user->id);
            $other = $duel->challenger_id === $otherId ? $duel->challenger : $duel->opponent;
            $totals = $duel->roundSet->plays->pluck('total_score', 'user_id');
            $mine = $duel->roundSet->plays->first(fn (Play $play) => $play->user_id === $user->id);

            $scores = [];
            $maxima = [];
            foreach ($handlers as $handler) {
                $round = $mine?->playRounds->first(fn (PlayRound $r) => $r->round->game === $handler->game());
                $scores[$handler->key()] = $round === null ? 0 : $round->score;
                $maxima[$handler->key()] = $handler->max();
            }

            return [
                'id' => $duel->id,
                'opponent' => ['id' => $other->id, 'name' => $other->name],
                'my_total' => (int) ($totals[$user->id] ?? 0),
                'opponent_total' => (int) ($totals[$otherId] ?? 0),
                'outcome' => Outcome::for($duel, $user->id)->value,
                'reason' => $duel->end_reason?->value,
                'finished_at' => $duel->finished_at?->toIso8601String(),
                'rounds' => $scores,
                'rounds_max' => $maxima,
            ];
        });

        return response()->json($page);
    }
}
