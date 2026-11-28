<?php

namespace App\Game\Rounds;

use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Game\RoundType;
use App\Models\GameRound;
use App\Models\QuizQuestion;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Quickfire: 10 questions in random order, 4 options each. Right +10, wrong -5, skip 0.
 * The server moves to the next question on answer; the 2.2 s pause that shows the right option is UI only.
 *
 * content: question_ids. state: index (current question), answers (chosen option per answered question, -1 = skip).
 */
class QuickfireRound extends Round
{
    /** @var Collection<int, QuizQuestion>|null */
    private ?Collection $questions = null;

    private ?int $questionsFor = null;

    public function type(): RoundType
    {
        return RoundType::Quickfire;
    }

    public function start(): array
    {
        $count = $this->count();
        $ids = QuizQuestion::query()->inRandomOrder()->limit($count)->pluck('id')->all();
        if (count($ids) < $count) {
            throw new NoContentException("Fewer than {$count} quiz questions: run the database seeder.");
        }

        return [
            'content' => ['question_ids' => $ids],
            'state' => ['index' => 0, 'answers' => []],
        ];
    }

    public function answer(GameRound $round, int $index, ?int $option): void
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
    }

    public function view(GameRound $round): array
    {
        $questions = $this->questions($round);
        $index = $round->state['index'];
        $current = $questions[$index] ?? null;

        $answers = [];
        foreach ($round->state['answers'] as $i => $chosen) {
            $q = $questions[$i];
            $answers[] = [
                'question' => $q->question,
                'options' => $q->options,
                'chosen' => $chosen < 0 ? null : $chosen,
                'correct' => $q->correct_option,
            ];
        }

        return [
            'index' => $index,
            'count' => $questions->count(),
            'question' => $current?->question,
            'options' => $current?->options,
            'answers' => $answers,
            'right' => count(array_filter($answers, fn (array $a) => $a['chosen'] === $a['correct'])),
            'done' => $index >= $questions->count(),
        ];
    }

    public function score(GameRound $round): int
    {
        $questions = $this->questions($round);
        $score = 0;
        foreach ($round->state['answers'] as $i => $chosen) {
            if ($chosen >= 0) {
                $score += $chosen === $questions[$i]->correct_option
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

    public function isCompleted(GameRound $round): bool
    {
        return $round->state['index'] >= $this->count();
    }

    private function count(): int
    {
        return config('game.quickfire.questions');
    }

    /**
     * @return Collection<int, QuizQuestion> in the round's order, keyed 0..n-1
     */
    private function questions(GameRound $round): Collection
    {
        if ($this->questions === null || $this->questionsFor !== $round->id) {
            $ids = $round->content['question_ids'];
            $byId = QuizQuestion::query()->whereIn('id', $ids)->get()->keyBy('id');
            $ordered = [];
            foreach ($ids as $id) {
                $ordered[] = $byId[$id] ?? throw new RuntimeException("Quiz question {$id} is gone.");
            }
            $this->questions = new Collection($ordered);
            $this->questionsFor = $round->id;
        }

        return $this->questions;
    }
}
