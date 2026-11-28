<?php

namespace Database\Factories;

use App\Models\StepPuzzle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StepPuzzle>
 */
class StepPuzzleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'answer' => $name = fake()->unique()->name(),
            'aliases' => [mb_strtolower($name)],
            'clues' => array_map(fn () => fake()->sentence(), range(1, 7)),
        ];
    }
}
