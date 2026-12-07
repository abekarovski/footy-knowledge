<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Game\RoundActionException;
use App\Models\PlayRound;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use RuntimeException;

/**
 * Associations: one puzzle of columns A-D with 4 clues each plus a final answer. Open fields and guess columns or
 * the final at any time. A column is worth max(2, min(5, 6 - opened fields)); the final 10 plus 5 per unsolved
 * column and reveals everything. Give up reveals everything for no further points.
 *
 * A column guess is right when it matches an alias of the column's answer entity or an extra alias; the final
 * when it has every keyword group, or equals the final text or one of its accepted spellings after norm().
 *
 * state: opened (field ids such as "A1"), solved (letter => ok|miss), final (null|ok|miss),
 * tried (wrong guesses as {target, guess}), points, message, play_ends_at and timed_out (the 60 second clock: both absent
 * on a round from before #132).
 */
class AssociationsRound extends Round
{
    public const array COLUMNS = ['A', 'B', 'C', 'D'];

    public function __construct(private readonly AnswerMatcher $matcher) {}

    public function game(): Game
    {
        return Game::Associations;
    }

    public function key(): string
    {
        return 'associations';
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
            'puzzle_ids' => $this->pickPuzzles($this->puzzlesNeeded(), 'No published Associations puzzle: run the database seeder.', $scope, $this->previousPuzzleIds($previous)),
            'state' => ['opened' => [], 'solved' => [], 'final' => null, 'tried' => [], 'points' => 0, 'message' => ''],
        ];
    }

    public function open(PlayRound $round, string $field): void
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
    public function guess(PlayRound $round, string $target, string $raw): void
    {
        $guess = TextNormalizer::norm($raw);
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

        $final = $this->puzzle($round)->solution['final'];
        if ($target === 'F') {
            $right = $this->matcher->hasKeys($guess, $final['keyword_groups'])
                || in_array($guess, array_map(TextNormalizer::norm(...), [$final['text'], ...$final['accept']]), true);
        } else {
            $column = $this->column($round, $target);
            $right = $this->matcher->isName($guess, $this->accepted($column['answer'], $column['extra_aliases']));
        }

        $points = 0;
        if ($right && $target === 'F') {
            $unsolved = $this->unsolved($round);
            $points = $this->points('association_final') + $this->points('association_per_column') * count($unsolved);
            $solved = $round->state['solved'];
            foreach ($unsolved as $letter) {
                $solved[$letter] = 'ok';
            }
            $this->update($round, [
                'solved' => $solved,
                'final' => 'ok',
                'points' => $round->state['points'] + $points,
                'message' => "Final answer: +{$points}.",
            ]);
        } elseif ($right) {
            $points = $this->worth($round, $target);
            $this->update($round, [
                'solved' => [...$round->state['solved'], $target => 'ok'],
                'points' => $round->state['points'] + $points,
                'message' => "Right, it’s {$this->column($round, $target)['answer']['text']}! +{$points}.",
            ]);
        } else {
            $text = mb_substr(mb_trim($raw), 0, 40);
            $this->update($round, [
                'tried' => [...$round->state['tried'], ['target' => $target, 'guess' => $text]],
                'message' => "“{$text}” is wrong.",
            ]);
        }
        $this->record($round, $target, mb_trim($raw), $guess, $right, $points);
    }

    public function giveUp(PlayRound $round): void
    {
        $this->assertOpen($round);
        $this->reveal($round, 'No points for the unsolved parts.');
    }

    public function view(PlayRound $round): array
    {
        $state = $round->state;
        $done = $state['final'] !== null;

        $fields = [];
        foreach ($state['opened'] as $field) {
            $fields[] = ['id' => $field, 'text' => $this->clues($round, $field[0])[(int) $field[1] - 1]];
        }

        $columns = [];
        foreach (self::COLUMNS as $letter) {
            $solved = $this->solved($round, $letter);
            $columns[] = [
                'letter' => $letter,
                'solved' => $solved,
                'solution' => $solved !== null ? $this->column($round, $letter)['answer']['text'] : null,
                'clues' => $solved !== null ? $this->clues($round, $letter) : null,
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
            'final' => ['result' => $state['final'], 'connection' => $done ? $this->puzzle($round)->solution['final']['text'] : null],
            'tried' => array_reverse(array_slice($state['tried'], -config('game.associations.tried_shown'))),
            'worth' => $worth,
            'points' => $state['points'],
            'message' => $state['message'],
            'done' => $done,
            ...$this->clock($round),
        ];
    }

    public function score(PlayRound $round): int
    {
        return $round->state['points'];
    }

    public function max(): int
    {
        return $this->points('association_final') + count(self::COLUMNS) * $this->points('association_per_column');
    }

    public function isCompleted(PlayRound $round): bool
    {
        return $round->state['final'] !== null;
    }

    public function worth(PlayRound $round, string $letter): int
    {
        $opened = count(array_filter($round->state['opened'], fn (string $f) => $f[0] === $letter));

        return max(2, min(5, 6 - $opened));
    }

    /** The clock ran out: as Give up, every unsolved part is missed and the points stay. */
    protected function expire(PlayRound $round): void
    {
        $this->reveal($round, 'Time is up. No points for the unsolved parts.');
    }

    private function reveal(PlayRound $round, string $message): void
    {
        $solved = $round->state['solved'];
        foreach ($this->unsolved($round) as $letter) {
            $solved[$letter] = 'miss';
        }
        $this->update($round, ['solved' => $solved, 'final' => 'miss', 'message' => $message]);
    }

    /**
     * @return list<string>
     */
    private function unsolved(PlayRound $round): array
    {
        return array_values(array_filter(self::COLUMNS, fn (string $c) => $this->solved($round, $c) === null));
    }

    private function solved(PlayRound $round, string $letter): ?string
    {
        return $round->state['solved'][$letter] ?? null;
    }

    private function assertOpen(PlayRound $round): void
    {
        if ($round->state['final'] !== null) {
            throw RoundActionException::conflict('The round is over.');
        }
    }

    /**
     * @return list<string>
     */
    private function clues(PlayRound $round, string $letter): array
    {
        foreach ($this->puzzle($round)->content['columns'] as $column) {
            if ($column['key'] === $letter) {
                return $column['clues'];
            }
        }
        throw new RuntimeException("Associations puzzle has no column {$letter}.");
    }

    /**
     * @return array{key: string, answer: array{text: string, entity_id: int|null}, extra_aliases: list<string>}
     */
    private function column(PlayRound $round, string $letter): array
    {
        foreach ($this->puzzle($round)->solution['columns'] as $column) {
            if ($column['key'] === $letter) {
                return $column;
            }
        }
        throw new RuntimeException("Associations puzzle has no column {$letter}.");
    }
}
