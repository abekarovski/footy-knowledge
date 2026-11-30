<?php

namespace App\Http\Resources;

use App\Models\FriendRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A friend request as the caller sees it: direction from the caller's side, the other player as a PlayerResource.
 * Stored requests are always pending; the accept, decline and accept-by-send answers pass their outcome as status.
 * The other player's relation (receiver for an outgoing request, sender for an incoming one) must be loaded.
 *
 * @mixin FriendRequest
 */
class FriendRequestResource extends JsonResource
{
    public function __construct(FriendRequest $resource, private readonly string $status = 'pending')
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $caller */
        $caller = $request->user();
        $outgoing = $caller->id === $this->sender_id;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'direction' => $outgoing ? 'outgoing' : 'incoming',
            'created_at' => $this->created_at?->toIso8601String(),
            'user' => new PlayerResource($outgoing ? $this->receiver : $this->sender),
        ];
    }
}
