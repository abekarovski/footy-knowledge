<?php

namespace Database\Factories;

use App\Models\AssociationPuzzle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssociationPuzzle>
 */
class AssociationPuzzleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'connection' => fake()->unique()->sentence(3),
            'final_keys' => [[fake()->word()]],
        ];
    }
}
