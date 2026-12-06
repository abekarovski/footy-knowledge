<?php

namespace App\Http\Controllers\Api;

use App\Friends\FriendGraph;
use App\Game\PlayerStats;
use App\Http\Controllers\Controller;
use App\Http\Resources\PlayerResource;
use App\Models\User;
use App\Versus\VersusStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in player's friends: the list (id and name only), a friend's stats next to the caller's and ending a
 * friendship from either side.
 */
class FriendController extends Controller
{
    public function index(Request $request, FriendGraph $graph): JsonResponse
    {
        return response()->json(['friends' => PlayerResource::collection($graph->friends($this->user($request)))]);
    }

    /**
     * A friend's matches and best single plays (ranked plays only) beside the caller's own (every play) and the
     * caller's battle record against that friend. 404 with the body of `destroy()` for a non-friend, an unknown id,
     * the caller and a deleted account; ids, names and numbers only.
     */
    public function stats(Request $request, FriendGraph $graph, PlayerStats $stats, VersusStats $versus, string $user): JsonResponse
    {
        $me = $this->user($request);
        $friend = $graph->friends($me)->firstWhere('id', (int) $user);
        if ($friend === null) {
            return response()->json(['message' => 'Not a friend.'], 404);
        }

        return response()->json([
            'friend' => [
                ...(new PlayerResource($friend))->resolve($request),
                'matches' => $stats->matches($friend, true),
                'singles' => $stats->singles($friend, true),
            ],
            'you' => ['matches' => $stats->matches($me), 'singles' => $stats->singles($me)],
            'versus' => $versus->headToHead($me, $friend->id),
        ], options: JSON_PRESERVE_ZERO_FRACTION);
    }

    /** 404 with one body whether the other player is no friend or does not exist. */
    public function destroy(Request $request, FriendGraph $graph, string $user): Response|JsonResponse
    {
        if (! $graph->remove($this->user($request), (int) $user)) {
            return response()->json(['message' => 'Not a friend.'], 404);
        }

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
