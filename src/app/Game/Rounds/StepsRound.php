<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Game\RoundActionException;
use App\Models\PlayRound;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

/**
 * Step by Step: one puzzle of 7 clues, hardest first. The step is the number of open clues. One guess per step; a
 * right guess on step n scores 20, 18, ... 8. A wrong guess on step 7 ends the round; Give up exists only on
 * step 7. A guess is right when it matches an alias of the answer entity or one of the puzzle's extra aliases.
 *
 * state: step, guessed (steps with a guess), tried (wrong guesses), done, win, points.
 */
class StepsRound extends Round
{
    private const int STEPS = 7;

    public function __construct(private readonly AnswerMatcher $matcher) {}

    public function game(): Game
    {
        return Game::StepByStep;
    }

    public function key(): string
    {
        return 'steps';
    }

    public function puzzlesNeeded(): int
    {
        return 1;
    }

    public function prepare(?Scope $scope = null, ?RoundSet $previous = null): array
    {
        return [
            'payload' => null,
            'secret' => null,
            'puzzle_ids' => $this->pickPuzzles($this->puzzlesNeeded(), 'No published Step by Step puzzle: run the database seeder.', $scope, $this->previousPuzzleIds($previous)),
            'state' => ['step' => 1, 'guessed' => [], 'tried' => [], 'done' => false, 'win' => false, 'points' => 0],
        ];
    }

    public function next(PlayRound $round): void
    {
        $this->assertOpen($round);
        if ($round->state['step'] >= self::STEPS) {
            throw RoundActionException::conflict('This is the last step.');
        }
        $this->update($round, ['step' => $round->state['step'] + 1]);
    }

    public function guess(PlayRound $round, string $raw): void
    {
        $guess = TextNormalizer::norm($raw);
        if ($guess === '') {
            throw RoundActionException::invalid('Type a guess.');
        }
        $this->assertOpen($round);
        $step = $round->state['step'];
        if (in_array($step, $round->state['guessed'], true)) {
            throw RoundActionException::conflict('You’ve guessed on this step. Open the next one.');
        }

        $solution = $this->puzzle($round)->solution;
        if ($this->matcher->isName($guess, $this->accepted($solution['answer'], $solution['extra_aliases']))) {
            $points = $this->points('steps')[$step - 1];
            $this->update($round, ['win' => true, 'done' => true, 'points' => $points]);
            $this->record($round, "step:{$step}", mb_trim($raw), $guess, true, $points);

            return;
        }

        $this->update($round, [
            'guessed' => [...$round->state['guessed'], $step],
            'tried' => [...$round->state['tried'], mb_substr(mb_trim($raw), 0, 40)],
            'done' => $step === self::STEPS,
        ]);
        $this->record($round, "step:{$step}", mb_trim($raw), $guess, false, 0);
    }

    public function giveUp(PlayRound $round): void
    {
        $this->assertOpen($round);
        if ($round->state['step'] < self::STEPS) {
            throw RoundActionException::conflict('You can give up only on the last step.');
        }
        $this->update($round, ['done' => true]);
    }

    public function view(PlayRound $round): array
    {
        $state = $round->state;
        $puzzle = $this->puzzle($round);
        $clues = $puzzle->content['steps'];
        $done = (bool) $state['done'];

        return [
            'step' => $state['step'],
            'steps' => self::STEPS,
            'step_points' => $this->points('steps'),
            'worth' => $this->points('steps')[$state['step'] - 1],
            'clues' => $done ? $clues : array_slice($clues, 0, $state['step']),
            'guessed_this_step' => in_array($state['step'], $state['guessed'], true),
            'tried' => $state['tried'],
            'done' => $done,
            'win' => (bool) $state['win'],
            'points' => $state['points'],
            'answer' => $done ? $puzzle->solution['answer']['text'] : null,
        ];
    }

    public function score(PlayRound $round): int
    {
        return $round->state['points'];
    }

    public function max(): int
    {
        return $this->points('steps')[0];
    }

    public function isCompleted(PlayRound $round): bool
    {
        return (bool) $round->state['done'];
    }

    private function assertOpen(PlayRound $round): void
    {
        if ($round->state['done']) {
            throw RoundActionException::conflict('The round is over.');
        }
    }
}
