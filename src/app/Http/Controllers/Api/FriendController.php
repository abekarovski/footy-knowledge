<?php

namespace App\Http\Controllers\Api;

use App\Friends\FriendGraph;
use App\Http\Controllers\Controller;
use App\Http\Resources\PlayerResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The signed-in player's friends: the list (id and name only) and ending a friendship from either side. */
class FriendController extends Controller
{
    public function index(Request $request, FriendGraph $graph): JsonResponse
    {
        return response()->json(['friends' => PlayerResource::collection($graph->friends($this->user($request)))]);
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
