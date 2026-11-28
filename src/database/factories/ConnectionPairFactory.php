<?php

namespace Database\Factories;

use App\Models\ConnectionPair;
use App\Models\ConnectionSet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConnectionPair>
 */
class ConnectionPairFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'connection_set_id' => ConnectionSet::factory(),
            'position' => fake()->numberBetween(0, 9),
            'left' => fake()->name(),
            'right' => fake()->country(),
        ];
    }
}
