<?php

namespace App\Game\Rounds;

use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Game\RoundType;
use App\Game\Support\AnswerMatcher;
use App\Game\Support\AnswerNormalizer;
use App\Models\AssociationColumn;
use App\Models\AssociationPuzzle;
use App\Models\GameRound;

/**
 * Associations: columns A-D of 4 clues each plus a final answer. Open fields and guess columns or the final at
 * any time. A column is worth max(2, min(5, 6 - opened fields)); the final 10 plus 5 per unsolved column and
 * reveals everything. Give up reveals everything for no further points.
 *
 * content: puzzle_id. state: opened (field ids such as "A1"), solved (letter => ok|miss), final (null|ok|miss),
 * tried (wrong guesses as {target, guess}), points, message.
 */
class AssociationsRound extends Round
{
    public const array COLUMNS = ['A', 'B', 'C', 'D'];

    /** @var array<int, AssociationPuzzle> */
    private array $puzzles = [];

    public function __construct(
        private readonly AnswerNormalizer $normalizer,
        private readonly AnswerMatcher $matcher,
    ) {}

    public function type(): RoundType
    {
        return RoundType::Associations;
    }

    public function start(): array
    {
        $puzzle = AssociationPuzzle::query()->has('columns', '=', 4)->inRandomOrder()->first()
            ?? throw new NoContentException('No Associations puzzle with 4 columns: run the database seeder.');

        return [
            'content' => ['puzzle_id' => $puzzle->id],
            'state' => ['opened' => [], 'solved' => [], 'final' => null, 'tried' => [], 'points' => 0, 'message' => ''],
        ];
    }

    public function open(GameRound $round, string $field): void
    {
        $this->assertOpen($round);
        if (! preg_match('/^[A-D][1-4]$/', $field)) {
            throw RoundActionException::invalid('Unknown field.');
        }
        if ($this->solved($round, $field[0]) !== null) {
            throw RoundActionException::conflict('That column is already solved.');
        }
        if (in_array($field, $round->state['opened'], true)) {
            throw RoundActionException::conflict('That field is already open.');
        }
        $this->update($round, ['opened' => [...$round->state['opened'], $field], 'message' => '']);
    }

    /**
     * @param  string  $target  A, B, C, D or F (the final answer)
     */
    public function guess(GameRound $round, string $target, string $raw): void
    {
        $guess = $this->normalizer->normalize($raw);
        if ($guess === '') {
            throw RoundActionException::invalid('Type a guess.');
        }
        $this->assertOpen($round);
        if (! in_array($target, [...self::COLUMNS, 'F'], true)) {
            throw RoundActionException::invalid('Unknown column.');
        }
        if ($target !== 'F' && $this->solved($round, $target) !== null) {
            throw RoundActionException::conflict('That column is already solved.');
        }

        $puzzle = $this->puzzle($round);
        if ($target === 'F') {
            $right = $this->matcher->hasKeys($guess, $puzzle->final_keys)
                || $guess === $this->normalizer->normalize($puzzle->connection);
        } else {
            $right = $this->matcher->isName($guess, $this->column($round, $target)->aliases);
        }

        if ($right && $target === 'F') {
            $unsolved = $this->unsolved($round);
            $value = $this->points('association_final') + $this->points('association_per_column') * count($unsolved);
            $solved = $round->state['solved'];
            foreach ($unsolved as $letter) {
                $solved[$letter] = 'ok';
            }
            $this->update($round, [
                'solved' => $solved,
                'final' => 'ok',
                'points' => $round->state['points'] + $value,
                'message' => "Final answer: +{$value}.",
            ]);
        } elseif ($right) {
            $value = $this->worth($round, $target);
            $this->update($round, [
                'solved' => [...$round->state['solved'], $target => 'ok'],
                'points' => $round->state['points'] + $value,
                'message' => "Right, it’s {$this->column($round, $target)->solution}! +{$value}.",
            ]);
        } else {
            $text = mb_substr(mb_trim($raw), 0, 40);
            $this->update($round, [
                'tried' => [...$round->state['tried'], ['target' => $target, 'guess' => $text]],
                'message' => "“{$text}” is wrong.",
            ]);
        }
    }

    public function giveUp(GameRound $round): void
    {
        $this->assertOpen($round);
        $solved = $round->state['solved'];
        foreach ($this->unsolved($round) as $letter) {
            $solved[$letter] = 'miss';
        }
        $this->update($round, ['solved' => $solved, 'final' => 'miss', 'message' => 'No points for the unsolved parts.']);
    }

    public function view(GameRound $round): array
    {
        $state = $round->state;
        $done = $state['final'] !== null;
        $puzzle = $this->puzzle($round);

        $fields = [];
        foreach ($state['opened'] as $field) {
            $fields[] = ['id' => $field, 'text' => $this->column($round, $field[0])->clues[(int) $field[1] - 1]];
        }

        $columns = [];
        foreach (self::COLUMNS as $letter) {
            $solved = $this->solved($round, $letter);
            $column = $this->column($round, $letter);
            $columns[] = [
                'letter' => $letter,
                'solved' => $solved,
                'solution' => $solved !== null ? $column->solution : null,
                'clues' => $solved !== null ? $column->clues : null,
            ];
        }

        $worth = null;
        if (! $done) {
            $worth = [];
            foreach ($this->unsolved($round) as $letter) {
                $worth[$letter] = $this->worth($round, $letter);
            }
            $worth['F'] = $this->points('association_final')
                + $this->points('association_per_column') * count($this->unsolved($round));
        }

        return [
            'fields' => $fields,
            'columns' => $columns,
            'final' => ['result' => $state['final'], 'connection' => $done ? $puzzle->connection : null],
            'tried' => array_reverse(array_slice($state['tried'], -config('game.associations.tried_shown'))),
            'worth' => $worth,
            'points' => $state['points'],
            'message' => $state['message'],
            'done' => $done,
        ];
    }

    public function score(GameRound $round): int
    {
        return $round->state['points'];
    }

    public function max(): int
    {
        return $this->points('association_final') + count(self::COLUMNS) * $this->points('association_per_column');
    }

    public function isCompleted(GameRound $round): bool
    {
        return $round->state['final'] !== null;
    }

    public function worth(GameRound $round, string $letter): int
    {
        $opened = count(array_filter($round->state['opened'], fn (string $f) => $f[0] === $letter));

        return max(2, min(5, 6 - $opened));
    }

    /**
     * @return list<string>
     */
    private function unsolved(GameRound $round): array
    {
        return array_values(array_filter(self::COLUMNS, fn (string $c) => $this->solved($round, $c) === null));
    }

    private function solved(GameRound $round, string $letter): ?string
    {
        return $round->state['solved'][$letter] ?? null;
    }

    private function assertOpen(GameRound $round): void
    {
        if ($round->state['final'] !== null) {
            throw RoundActionException::conflict('The round is over.');
        }
    }

    private function column(GameRound $round, string $letter): AssociationColumn
    {
        return $this->puzzle($round)->columns->firstOrFail('letter', $letter);
    }

    private function puzzle(GameRound $round): AssociationPuzzle
    {
        $id = $round->content['puzzle_id'];

        return $this->puzzles[$id] ??= AssociationPuzzle::query()->with('columns')->findOrFail($id);
    }
}
