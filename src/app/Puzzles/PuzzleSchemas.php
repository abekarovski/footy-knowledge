<?php

namespace App\Puzzles;

use App\Enums\Game;

final class PuzzleSchemas
{
    public static function for(Game $game): PuzzleSchema
    {
        return match ($game) {
            Game::Connections => new ConnectionsSchema,
            Game::Quickfire => new QuickfireSchema,
            Game::StepByStep => new StepByStepSchema,
            Game::Associations => new AssociationsSchema,
            Game::LongestWord => new LongestWordSchema,
        };
    }
}
