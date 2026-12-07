<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\Rounds\ConnectionsRound;
use App\Http\Requests\Game\MatchConnectionRequest;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\PlayRound;

class ConnectionsController extends RoundController
{
    public function start(Play $game): GameResource
    {
        return $this->begin($game, Game::Connections);
    }

    public function match(MatchConnectionRequest $request, Play $game, ConnectionsRound $round): GameResource
    {
        $left = (int) $request->validated('left_id');
        $right = (string) $request->validated('right_id');

        return $this->act($game, Game::Connections, fn (PlayRound $r) => $round->match($r, $left, $right));
    }

    public function finish(Play $game, ConnectionsRound $round): GameResource
    {
        return $this->act($game, Game::Connections, fn (PlayRound $r) => $round->finish($r));
    }
}
