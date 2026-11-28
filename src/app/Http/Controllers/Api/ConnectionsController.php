<?php

namespace App\Http\Controllers\Api;

use App\Game\Rounds\ConnectionsRound;
use App\Game\RoundType;
use App\Http\Requests\Game\MatchConnectionRequest;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\GameRound;

class ConnectionsController extends RoundController
{
    public function match(MatchConnectionRequest $request, Game $game, ConnectionsRound $round): GameResource
    {
        $left = (int) $request->validated('left_id');
        $right = (string) $request->validated('right_id');

        return $this->act($game, RoundType::Connections, fn (GameRound $r) => $round->match($r, $left, $right));
    }

    public function finish(Game $game, ConnectionsRound $round): GameResource
    {
        return $this->act($game, RoundType::Connections, fn (GameRound $r) => $round->finish($r));
    }
}
