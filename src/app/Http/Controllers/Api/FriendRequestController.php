<?php

namespace App\Http\Controllers\Api;

use App\Friends\FriendGraph;
use App\Http\Controllers\Controller;
use App\Http\Requests\Friends\SendFriendRequestRequest;
use App\Http\Resources\FriendRequestResource;
use App\Models\FriendRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in player's pending friend requests: list, incoming count, send, accept, decline, cancel. A request the
 * caller may not answer or cancel, an unknown id and an already handled request all answer the same 404 body, so
 * the answer never tells whether a request exists. Other players appear only as PlayerResource (no email).
 */
class FriendRequestController extends Controller
{
    private const string NOT_FOUND = 'Request not found.';

    public function index(Request $request, FriendGraph $graph): JsonResponse
    {
        $requests = $graph->requests($this->user($request));

        return response()->json([
            'incoming' => $this->collection($requests['incoming']->all()),
            'outgoing' => $this->collection($requests['outgoing']->all()),
        ]);
    }

    public function count(Request $request, FriendGraph $graph): JsonResponse
    {
        return response()->json(['incoming' => $graph->incomingCount($this->user($request))]);
    }

    /** 201 with the new request, or 200 when the send accepted the other player's pending request. */
    public function store(SendFriendRequestRequest $request, FriendGraph $graph): JsonResponse
    {
        $sent = $graph->send($this->user($request), $request->email(), $request->userId());

        return $sent['accepted']
            ? $this->answer(new FriendRequestResource($sent['request'], 'accepted'))
            : $this->answer(new FriendRequestResource($sent['request']), 201);
    }

    public function accept(Request $request, FriendGraph $graph, string $id): JsonResponse
    {
        $accepted = $graph->accept($this->user($request), (int) $id);

        return $accepted === null ? $this->notFound() : $this->answer(new FriendRequestResource($accepted, 'accepted'));
    }

    public function decline(Request $request, FriendGraph $graph, string $id): JsonResponse
    {
        $declined = $graph->decline($this->user($request), (int) $id);

        return $declined === null ? $this->notFound() : $this->answer(new FriendRequestResource($declined, 'declined'));
    }

    public function destroy(Request $request, FriendGraph $graph, string $id): Response|JsonResponse
    {
        return $graph->cancel($this->user($request), (int) $id) ? response()->noContent() : $this->notFound();
    }

    /**
     * @param  list<FriendRequest>  $requests
     * @return list<FriendRequestResource>
     */
    private function collection(array $requests): array
    {
        return array_map(fn (FriendRequest $r) => new FriendRequestResource($r), $requests);
    }

    private function answer(FriendRequestResource $resource, int $status = 200): JsonResponse
    {
        return response()->json(['request' => $resource], $status);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => self::NOT_FOUND], 404);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
