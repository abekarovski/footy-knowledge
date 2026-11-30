<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Game\RoundActionException;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Support\TextNormalizer;

/**
 * Quickfire: 10 puzzles (one question each) in random order, 4 options each. Right +10, wrong -5, skip 0.
 * The server moves to the next question on answer; the 2.2 s pause that shows the right option is UI only.
 *
 * round_puzzles: the 10 questions, positions 1-10.
 * state: index (current question, 0-based), answers (chosen option per answered question, -1 = skip).
 */
class QuickfireRound extends Round
{
    public function game(): Game
    {
        return Game::Quickfire;
    }

    public function key(): string
    {
        return 'quickfire';
    }

    public function prepare(?Scope $scope = null, ?RoundSet $previous = null): array
    {
        $count = $this->puzzlesNeeded();

        return [
            'payload' => null,
            'secret' => null,
            'puzzle_ids' => $this->pickPuzzles($count, "Fewer than {$count} published Quickfire puzzles: run the database seeder.", $scope, $this->previousPuzzleIds($previous)),
            'state' => ['index' => 0, 'answers' => []],
        ];
    }

    public function answer(PlayRound $round, int $index, ?int $option): void
    {
        $current = $round->state['index'];
        if ($current >= $this->count()) {
            throw RoundActionException::conflict('There are no more questions.');
        }
        if ($index !== $current) {
            throw RoundActionException::conflict('That question has already been answered.');
        }
        if ($option !== null && ($option < 0 || $option > 3)) {
            throw RoundActionException::invalid('Pick one of the four options.');
        }
        $answers = $round->state['answers'];
        $answers[] = $option ?? -1;
        $this->update($round, ['index' => $current + 1, 'answers' => $answers]);

        $puzzle = $this->puzzles($round)[$current];
        $right = $option !== null && $option === $this->correct($puzzle);
        $text = $option === null ? '' : $puzzle->content['options'][$option];
        $points = $option === null ? 0 : ($right ? $this->points('quickfire_right') : $this->points('quickfire_wrong'));
        $this->record($round, 'q:'.($current + 1), $text, TextNormalizer::norm($text), $right, $points);
    }

    public function view(PlayRound $round): array
    {
        $puzzles = $this->puzzles($round);
        $index = $round->state['index'];
        $current = $puzzles[$index] ?? null;

        $answers = [];
        foreach ($round->state['answers'] as $i => $chosen) {
            $puzzle = $puzzles[$i];
            $answers[] = [
                'question' => $puzzle->content['question'],
                'options' => $puzzle->content['options'],
                'chosen' => $chosen < 0 ? null : $chosen,
                'correct' => $this->correct($puzzle),
            ];
        }

        return [
            'index' => $index,
            'count' => count($puzzles),
            'question' => $current?->content['question'],
            'options' => $current?->content['options'],
            'answers' => $answers,
            'right' => count(array_filter($answers, fn (array $a) => $a['chosen'] === $a['correct'])),
            'done' => $index >= count($puzzles),
        ];
    }

    public function score(PlayRound $round): int
    {
        $puzzles = $this->puzzles($round);
        $score = 0;
        foreach ($round->state['answers'] as $i => $chosen) {
            if ($chosen >= 0) {
                $score += $chosen === $this->correct($puzzles[$i])
                    ? $this->points('quickfire_right')
                    : $this->points('quickfire_wrong');
            }
        }

        return $score;
    }

    public function max(): int
    {
        return $this->count() * $this->points('quickfire_right');
    }

    public function isCompleted(PlayRound $round): bool
    {
        return $round->state['index'] >= $this->count();
    }

    public function puzzlesNeeded(): int
    {
        return config('game.quickfire.questions');
    }

    private function count(): int
    {
        return $this->puzzlesNeeded();
    }

    private function correct(Puzzle $puzzle): int
    {
        return (int) $puzzle->solution['answer_index'];
    }
}
