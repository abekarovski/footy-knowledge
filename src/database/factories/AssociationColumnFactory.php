<?php

namespace Database\Factories;

use App\Models\AssociationColumn;
use App\Models\AssociationPuzzle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssociationColumn>
 */
class AssociationColumnFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'association_puzzle_id' => AssociationPuzzle::factory(),
            'letter' => 'A',
            'clues' => [fake()->word(), fake()->word(), fake()->word(), fake()->word()],
            'solution' => $name = fake()->name(),
            'aliases' => [mb_strtolower($name)],
        ];
    }
}
