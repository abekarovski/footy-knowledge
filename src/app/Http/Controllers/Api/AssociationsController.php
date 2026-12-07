<?php

namespace App\Http\Controllers\Api;

use App\Enums\Game;
use App\Game\Rounds\AssociationsRound;
use App\Http\Requests\Game\AssociationGuessRequest;
use App\Http\Requests\Game\OpenFieldRequest;
use App\Http\Resources\GameResource;
use App\Models\Play;
use App\Models\PlayRound;

class AssociationsController extends RoundController
{
    public function start(Play $game): GameResource
    {
        return $this->begin($game, Game::Associations);
    }

    public function open(OpenFieldRequest $request, Play $game, AssociationsRound $round): GameResource
    {
        $field = (string) $request->validated('field');

        return $this->act($game, Game::Associations, fn (PlayRound $r) => $round->open($r, $field));
    }

    public function guess(AssociationGuessRequest $request, Play $game, AssociationsRound $round): GameResource
    {
        $target = (string) $request->validated('target');
        $guess = (string) $request->validated('guess');

        return $this->act($game, Game::Associations, fn (PlayRound $r) => $round->guess($r, $target, $guess));
    }

    public function giveUp(Play $game, AssociationsRound $round): GameResource
    {
        return $this->act($game, Game::Associations, fn (PlayRound $r) => $round->giveUp($r));
    }
}
