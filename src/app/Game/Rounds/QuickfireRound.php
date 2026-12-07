<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Support\TextNormalizer;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * Quickfire: 10 puzzles (one question each) asked easy to hard, 4/4/2: 4 easy, 4 medium and 2 hard by
 * puzzles.difficulty (1, 2 or 3; none counts as medium). 4 options each.
 * Right +3, wrong -1, skip 0 (#137): round maximum 30, minimum -10.
 * The server moves to the next question on answer; the 2.2 s pause that shows the right option is UI only.
 *
 * round_puzzles: the 10 questions, positions 1-10.
 * state: index (current question, 0-based), answers (chosen option per answered question, -1 = skip), play_ends_at and
 * timed_out (the 60 second clock: both absent on a round from before #132; a timed out round is over with the
 * questions it has answered).
 */
class QuickfireRound extends Round
{
    /** The levels a short level is filled from, in order: the adjacent one first (medium: easy before hard). */
    private const array FILL = [1 => [2, 3], 2 => [1, 3], 3 => [2, 1]];

    /**
     * How many questions of each level a round of $count asks: 40 % easy, 40 % medium and the rest hard.
     *
     * @return array<int, int> difficulty => questions
     */
    public static function mix(int $count): array
    {
        $share = (int) round($count * 0.4);

        return [1 => $share, 2 => $share, 3 => $count - 2 * $share];
    }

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
            'puzzle_ids' => $this->pickMix($count, $scope, $this->previousPuzzleIds($previous)),
            'state' => ['index' => 0, 'answers' => []],
        ];
    }

    public function answer(PlayRound $round, int $index, ?int $option): void
    {
        if ($round->state['timed_out'] ?? false) {
            throw RoundActionException::conflict('The round is over.');
        }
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
        $done = $this->isCompleted($round);
        $current = $done ? null : ($puzzles[$index] ?? null);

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
            'done' => $done,
            ...$this->clock($round),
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
        return $round->state['index'] >= $this->count() || ($round->state['timed_out'] ?? false);
    }

    public function puzzlesNeeded(): int
    {
        return config('game.quickfire.questions');
    }

    /**
     * Ids of $count different eligible puzzles in the order they are asked (see mix()). Puzzles in $avoid are left
     * out; when that leaves fewer than $count in total, the pick is made again from all of them.
     *
     * @param  list<int>  $avoid
     * @return list<int>
     */
    private function pickMix(int $count, ?Scope $scope, array $avoid): array
    {
        $ids = $this->drawMix($count, $scope, $avoid);
        if (count($ids) !== $count && $avoid !== []) {
            $ids = $this->drawMix($count, $scope, []);
        }

        return count($ids) === $count
            ? $ids
            : throw new NoContentException("Fewer than {$count} published Quickfire puzzles: run the database seeder.");
    }

    /**
     * One random draw without the puzzles in $without: each level gives its share, a short level is filled from what
     * the levels of FILL have left over. Easy first, then medium, then hard, each puzzle at its own level; fewer than
     * $count ids when there are not that many puzzles.
     *
     * @param  list<int>  $without
     * @return list<int>
     */
    private function drawMix(int $count, ?Scope $scope, array $without): array
    {
        $picked = $spare = $short = [];
        foreach (self::mix($count) as $level => $share) {
            $ids = $this->ofLevel($this->eligiblePuzzles($scope, $without), $level)
                ->inRandomOrder()
                ->limit($count)
                ->pluck('id')
                ->all();
            $picked[$level] = array_slice($ids, 0, $share);
            $spare[$level] = array_slice($ids, $share);
            $short[$level] = $share - count($picked[$level]);
        }

        foreach ($short as $level => $missing) {
            foreach (self::FILL[$level] as $from) {
                $taken = array_splice($spare[$from], 0, $missing);
                $picked[$from] = [...$picked[$from], ...$taken];
                $missing -= count($taken);
            }
        }

        return [...$picked[1], ...$picked[2], ...$picked[3]];
    }

    /**
     * @param  EloquentBuilder<Puzzle>  $query
     * @return EloquentBuilder<Puzzle>
     */
    private function ofLevel(EloquentBuilder $query, int $level): EloquentBuilder
    {
        return $level === 2
            ? $query->where(fn (EloquentBuilder $q) => $q->where('difficulty', 2)->orWhereNull('difficulty'))
            : $query->where('difficulty', $level);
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
