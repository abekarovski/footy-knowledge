<?php

namespace App\Http\Controllers\Api;

use App\Game\Rounds\AssociationsRound;
use App\Game\RoundType;
use App\Http\Requests\Game\AssociationGuessRequest;
use App\Http\Requests\Game\OpenFieldRequest;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\GameRound;

class AssociationsController extends RoundController
{
    public function open(OpenFieldRequest $request, Game $game, AssociationsRound $round): GameResource
    {
        $field = (string) $request->validated('field');

        return $this->act($game, RoundType::Associations, fn (GameRound $r) => $round->open($r, $field));
    }

    public function guess(AssociationGuessRequest $request, Game $game, AssociationsRound $round): GameResource
    {
        $target = (string) $request->validated('target');
        $guess = (string) $request->validated('guess');

        return $this->act($game, RoundType::Associations, fn (GameRound $r) => $round->guess($r, $target, $guess));
    }

    public function giveUp(Game $game, AssociationsRound $round): GameResource
    {
        return $this->act($game, RoundType::Associations, fn (GameRound $r) => $round->giveUp($r));
    }
}
