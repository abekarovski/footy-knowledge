<?php

namespace Database\Factories;

use App\Models\QuizQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QuizQuestion>
 */
class QuizQuestionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'question' => fake()->unique()->sentence().'?',
            'options' => [fake()->word(), fake()->word(), fake()->word(), fake()->word()],
            'correct_option' => fake()->numberBetween(0, 3),
        ];
    }
}
