<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Random\Randomizer;

/**
 * Step by Step: one puzzle of 7 clues, hardest first. The step is the number of open clues. One guess per step; a
 * right guess on step n scores 20, 18, ... 8. A wrong guess on step 7 ends the round; Give up exists only on
 * step 7. A guess is right when it matches an alias of the answer entity or one of the puzzle's extra aliases.
 *
 * A round draws its puzzle's difficulty by the weights of config game.steps.mix (1 easy, 2 medium, 3 hard; none counts
 * as medium), a level without a puzzle left out, then a random puzzle of that level.
 *
 * state: step, guessed (steps with a guess), tried (wrong guesses), done, win, points, play_ends_at and timed_out (the
 * 60 second clock: both absent on a round from before #132).
 */
class StepsRound extends Round
{
    private const int STEPS = 7;

    private const string MISSING = 'No published Step by Step puzzle: run the database seeder.';

    public function __construct(private readonly AnswerMatcher $matcher, private readonly Randomizer $random) {}

    /**
     * The level to draw: the weights of the levels in $available, one of them picked by weight; null when none of
     * them has a positive weight.
     *
     * @param  array<int, int>  $weights  level => weight
     * @param  list<int>  $available  the levels that have a puzzle
     */
    public static function level(Randomizer $random, array $weights, array $available): ?int
    {
        $levels = [];
        foreach ($available as $level) {
            if (($weights[$level] ?? 0) > 0) {
                $levels[$level] = $weights[$level];
            }
        }
        if ($levels === []) {
            return null;
        }
        ksort($levels);

        $pick = $random->getInt(1, array_sum($levels));
        foreach ($levels as $level => $weight) {
            $pick -= $weight;
            if ($pick <= 0) {
                return $level;
            }
        }

        return array_key_last($levels);
    }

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
        $avoid = $this->previousPuzzleIds($previous);
        $levels = $this->levels($scope, $avoid);
        if ($levels === [] && $avoid !== []) {
            $avoid = [];
            $levels = $this->levels($scope, []);
        }
        if ($levels === []) {
            throw new NoContentException(self::MISSING);
        }

        // A level the puzzles have but the mix gives no weight is drawn from them alone, so a mix never empties a game.
        $level = self::level($this->random, config('game.steps.mix'), $levels) ?? $levels[$this->random->getInt(0, count($levels) - 1)];

        return [
            'payload' => null,
            'secret' => null,
            'puzzle_ids' => $this->pickPuzzles(
                $this->puzzlesNeeded(),
                self::MISSING,
                $scope,
                $avoid,
                fn (EloquentBuilder $query) => $this->ofLevel($query, $level),
            ),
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
            ...$this->clock($round),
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

    protected function expire(PlayRound $round): void
    {
        $this->update($round, ['done' => true]);
    }

    /**
     * The difficulty levels (1 to 3, none counts as 2) of the eligible puzzles, ascending.
     *
     * @param  list<int>  $avoid
     * @return list<int>
     */
    private function levels(?Scope $scope, array $avoid): array
    {
        return $this->eligiblePuzzles($scope, $avoid)
            ->distinct()
            ->pluck('difficulty')
            ->map(fn ($difficulty) => $difficulty === null ? 2 : (int) $difficulty)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  EloquentBuilder<Puzzle>  $query
     */
    private function ofLevel(EloquentBuilder $query, int $level): void
    {
        $level === 2
            ? $query->where(fn (EloquentBuilder $q) => $q->where('difficulty', 2)->orWhereNull('difficulty'))
            : $query->where('difficulty', $level);
    }

    private function assertOpen(PlayRound $round): void
    {
        if ($round->state['done']) {
            throw RoundActionException::conflict('The round is over.');
        }
    }
}
