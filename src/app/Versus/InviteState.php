<?php

namespace App\Versus;

use App\Models\DuelInvite;

/**
 * An invite as one of its players sees it: the only builder of the invite payload, for HTTP and for the broadcast.
 * Hand-built scalars: ids, names, the status and the deadline.
 */
final class InviteState
{
    /**
     * @return array{id: int, status: string, role: string, challenger: array{id: int, name: string}, opponent: array{id: int, name: string}, expires_at_ms: int, duel_id: int|null}
     */
    public static function for(DuelInvite $invite, int $viewerId): array
    {
        return [
            'id' => $invite->id,
            'status' => $invite->status->value,
            'role' => $viewerId === $invite->challenger_id ? 'challenger' : 'opponent',
            'challenger' => ['id' => $invite->challenger_id, 'name' => $invite->challenger->name],
            'opponent' => ['id' => $invite->opponent_id, 'name' => $invite->opponent->name],
            'expires_at_ms' => $invite->expires_at->getTimestampMs(),
            'duel_id' => $invite->duel_id,
        ];
    }
}
