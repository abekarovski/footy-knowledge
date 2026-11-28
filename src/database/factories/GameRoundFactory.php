<?php

namespace Database\Factories;

use App\Game\RoundType;
use App\Models\Game;
use App\Models\GameRound;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GameRound>
 */
class GameRoundFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'game_id' => Game::factory(),
            'type' => RoundType::Steps,
            'content' => [],
            'state' => [],
            'score' => 0,
        ];
    }
}
