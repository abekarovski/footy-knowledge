<?php

namespace App\Http\Controllers\Api;

use App\Game\GameService;
use App\Http\Controllers\Controller;
use App\Http\Resources\GameResource;
use App\Models\Duel;
use App\Models\Play;
use App\Models\User;
use App\Versus\DuelReferee;
use App\Versus\DuelState;
use App\Versus\InviteState;
use App\Versus\VersusException;
use App\Versus\VersusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The battle the caller is in: its state, the caller's game, Forfeit and the heartbeat; and any battle of the caller. */
class VersusController extends Controller
{
    public function __construct(
        private readonly VersusService $versus,
        private readonly DuelReferee $referee,
        private readonly GameService $games,
    ) {}

    /** The invite waiting for the caller and the running battle: what the client reads on every load. */
    public function current(Request $request): JsonResponse
    {
        $user = $this->user($request);
        [$invite, $duel] = $this->versus->current($user);

        return response()->json([
            'invite' => $invite === null ? null : InviteState::for($invite->load(['challenger', 'opponent']), $user->id),
            'duel' => $duel === null ? null : DuelState::for($duel->load(['challenger', 'opponent']), $user->id),
            'now' => now()->getTimestampMs(),
            'heartbeat_ms' => (int) config('versus.heartbeat_seconds') * 1000,
        ]);
    }

    public function duel(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return $this->state($this->running($user), $user);
    }

    public function game(Request $request): GameResource
    {
        $user = $this->user($request);
        $duel = $this->running($user);
        $play = Play::query()->where('round_set_id', $duel->round_set_id)->where('user_id', $user->id)->firstOrFail();

        return new GameResource($this->games->refresh($play));
    }

    public function forfeit(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return $this->state($this->versus->forfeit($user), $user);
    }

    public function heartbeat(Request $request): Response
    {
        $this->versus->heartbeat($this->user($request));

        return response()->noContent();
    }

    public function show(Request $request, Duel $duel): JsonResponse
    {
        $user = $this->user($request);
        if (! $duel->isPlayer($user->id)) {
            throw VersusException::forbidden();
        }

        return $this->state($this->referee->settle($duel), $user);
    }

    /** The caller's running battle, with passed deadlines applied; a battle that just ended is none. */
    private function running(User $user): Duel
    {
        $duel = $this->versus->activeDuelOf($user) ?? throw VersusException::noBattle();
        $duel = $this->referee->settle($duel);

        return $duel->isActive() ? $duel : throw VersusException::noBattle();
    }

    private function state(Duel $duel, User $user): JsonResponse
    {
        $duel->load(['challenger', 'opponent']);

        return response()->json([...DuelState::for($duel, $user->id), 'now' => now()->getTimestampMs()]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
