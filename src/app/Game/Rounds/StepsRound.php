<?php

namespace App\Game\Rounds;

use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Game\RoundType;
use App\Game\Support\AnswerMatcher;
use App\Game\Support\AnswerNormalizer;
use App\Models\GameRound;
use App\Models\StepPuzzle;

/**
 * Step by Step: 7 clues, hardest first. The step is the number of open clues. One guess per step; a right guess
 * on step n scores 20, 18, ... 8. A wrong guess on step 7 ends the round; Give up exists only on step 7.
 *
 * content: puzzle_id. state: step, guessed (steps with a guess), tried (wrong guesses), done, win, points.
 */
class StepsRound extends Round
{
    private const int STEPS = 7;

    /** @var array<int, StepPuzzle> */
    private array $puzzles = [];

    public function __construct(
        private readonly AnswerNormalizer $normalizer,
        private readonly AnswerMatcher $matcher,
    ) {}

    public function type(): RoundType
    {
        return RoundType::Steps;
    }

    public function start(): array
    {
        $puzzle = StepPuzzle::query()->inRandomOrder()->get()->first(fn (StepPuzzle $p) => count($p->clues) === self::STEPS)
            ?? throw new NoContentException('No Step by Step puzzle with 7 clues: run the database seeder.');

        return [
            'content' => ['puzzle_id' => $puzzle->id],
            'state' => ['step' => 1, 'guessed' => [], 'tried' => [], 'done' => false, 'win' => false, 'points' => 0],
        ];
    }

    public function next(GameRound $round): void
    {
        $this->assertOpen($round);
        if ($round->state['step'] >= self::STEPS) {
            throw RoundActionException::conflict('This is the last step.');
        }
        $this->update($round, ['step' => $round->state['step'] + 1]);
    }

    public function guess(GameRound $round, string $raw): void
    {
        $guess = $this->normalizer->normalize($raw);
        if ($guess === '') {
            throw RoundActionException::invalid('Type a guess.');
        }
        $this->assertOpen($round);
        $step = $round->state['step'];
        if (in_array($step, $round->state['guessed'], true)) {
            throw RoundActionException::conflict('You’ve guessed on this step. Open the next one.');
        }

        if ($this->matcher->isName($guess, $this->puzzle($round)->aliases)) {
            $this->update($round, ['win' => true, 'done' => true, 'points' => $this->points('steps')[$step - 1]]);

            return;
        }

        $this->update($round, [
            'guessed' => [...$round->state['guessed'], $step],
            'tried' => [...$round->state['tried'], mb_substr(mb_trim($raw), 0, 40)],
            'done' => $step === self::STEPS,
        ]);
    }

    public function giveUp(GameRound $round): void
    {
        $this->assertOpen($round);
        if ($round->state['step'] < self::STEPS) {
            throw RoundActionException::conflict('You can give up only on the last step.');
        }
        $this->update($round, ['done' => true]);
    }

    public function view(GameRound $round): array
    {
        $state = $round->state;
        $puzzle = $this->puzzle($round);
        $done = (bool) $state['done'];

        return [
            'step' => $state['step'],
            'steps' => self::STEPS,
            'step_points' => $this->points('steps'),
            'worth' => $this->points('steps')[$state['step'] - 1],
            'clues' => $done ? $puzzle->clues : array_slice($puzzle->clues, 0, $state['step']),
            'guessed_this_step' => in_array($state['step'], $state['guessed'], true),
            'tried' => $state['tried'],
            'done' => $done,
            'win' => (bool) $state['win'],
            'points' => $state['points'],
            'answer' => $done ? $puzzle->answer : null,
        ];
    }

    public function score(GameRound $round): int
    {
        return $round->state['points'];
    }

    public function max(): int
    {
        return $this->points('steps')[0];
    }

    public function isCompleted(GameRound $round): bool
    {
        return (bool) $round->state['done'];
    }

    private function assertOpen(GameRound $round): void
    {
        if ($round->state['done']) {
            throw RoundActionException::conflict('The round is over.');
        }
    }

    private function puzzle(GameRound $round): StepPuzzle
    {
        $id = $round->content['puzzle_id'];

        return $this->puzzles[$id] ??= StepPuzzle::query()->findOrFail($id);
    }
}
