<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Versus\ChallengeRequest;
use App\Models\Duel;
use App\Models\DuelInvite;
use App\Models\User;
use App\Versus\DuelState;
use App\Versus\InviteState;
use App\Versus\VersusException;
use App\Versus\VersusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Versus invites: challenge by email or player id, accept, decline, cancel, and a Rematch of a finished battle. */
class VersusInviteController extends Controller
{
    public function __construct(private readonly VersusService $versus) {}

    public function store(ChallengeRequest $request): JsonResponse
    {
        $invite = $this->versus->challenge($this->user($request), $request->player());

        return $this->invite($invite, $this->user($request), 201);
    }

    public function rematch(Request $request, Duel $duel): JsonResponse
    {
        $user = $this->user($request);
        if (! $duel->isPlayer($user->id)) {
            throw VersusException::forbidden();
        }
        $invite = $this->versus->challenge($user, (string) $duel->otherPlayer($user->id), $duel);

        return $this->invite($invite, $user, 201);
    }

    public function accept(Request $request, DuelInvite $invite): JsonResponse
    {
        $user = $this->user($request);
        $duel = $this->versus->accept($invite, $user);

        return response()->json([
            'invite' => InviteState::for($invite->refresh()->load(['challenger', 'opponent']), $user->id),
            'duel' => DuelState::for($duel->load(['challenger', 'opponent']), $user->id),
            'now' => now()->getTimestampMs(),
        ], 201);
    }

    public function decline(Request $request, DuelInvite $invite): JsonResponse
    {
        $user = $this->user($request);

        return $this->invite($this->versus->decline($invite, $user), $user, 200);
    }

    public function cancel(Request $request, DuelInvite $invite): JsonResponse
    {
        $user = $this->user($request);

        return $this->invite($this->versus->cancel($invite, $user), $user, 200);
    }

    private function invite(DuelInvite $invite, User $user, int $status): JsonResponse
    {
        $invite->load(['challenger', 'opponent']);

        return response()->json([...InviteState::for($invite, $user->id), 'now' => now()->getTimestampMs()], $status);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
