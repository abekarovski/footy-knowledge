<?php

namespace Database\Factories;

use App\Models\ConnectionSet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConnectionSet>
 */
class ConnectionSetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->unique()->sentence(4),
        ];
    }
}
