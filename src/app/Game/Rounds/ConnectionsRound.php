<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Game\RoundActionException;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Support\TextNormalizer;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Random\Randomizer;

/**
 * Connections: one puzzle of 8 pairs (10 in a round from before #86), the right column shuffled. Pick a left item,
 * then a right one: one try per left item, 2 points a correct link. Finish ends the round and counts every unlinked
 * item as missed. A stored round keeps the size it was made with: its pairs, remaining tries and maximum come from
 * the round, never from the configured size.
 *
 * A new round draws a category first, evenly (the puzzles without one are one group), then a puzzle in it.
 *
 * Left items are identified by their pair index (0-7). Right items get a random token per round, so neither
 * their ids nor their order give the pairing away.
 *
 * rounds.payload: right_order (pair indices in the order the right column shows them).
 * rounds.secret: tokens (pair index => token). state: matches (left index => true|false), done, play_ends_at and
 * timed_out (the 60 second clock: both absent on a round from before #132).
 */
class ConnectionsRound extends Round
{
    public function game(): Game
    {
        return Game::Connections;
    }

    public function key(): string
    {
        return 'connections';
    }

    public function puzzlesNeeded(): int
    {
        return 1;
    }

    public function prepare(?Scope $scope = null, ?RoundSet $previous = null): array
    {
        $avoid = $this->previousPuzzleIds($previous);
        $ids = $this->pickPuzzles($this->puzzlesNeeded(), 'No published Connections puzzle: run the database seeder.', $scope, $avoid, $this->drawCategory($scope, $avoid));
        // The size of the picked puzzle, not the configured one: between a deploy's code switch and its db:seed the
        // puzzles published are still the ones of ten pairs.
        $count = count(Puzzle::query()->findOrFail($ids[0])->solution['pairs']);

        $tokens = [];
        foreach (range(0, $count - 1) as $i) {
            $tokens[] = Str::random(12);
        }

        return [
            'payload' => ['right_order' => (new Randomizer)->shuffleArray(range(0, $count - 1))],
            'secret' => ['tokens' => $tokens],
            'puzzle_ids' => $ids,
            'state' => ['matches' => [], 'done' => false],
        ];
    }

    public function match(PlayRound $round, int $left, string $rightToken): void
    {
        $this->assertOpen($round);
        $matches = $this->matches($round);
        $tokens = $this->tokens($round);
        if (! array_key_exists($left, $tokens)) {
            throw RoundActionException::invalid('Unknown item on the left.');
        }
        if (array_key_exists($left, $matches)) {
            throw RoundActionException::conflict('That item has already been played.');
        }
        $right = array_search($rightToken, $tokens, true);
        if ($right === false) {
            throw RoundActionException::invalid('Unknown item on the right.');
        }
        if (($matches[$right] ?? null) === true) {
            throw RoundActionException::conflict('That item is already linked.');
        }

        $ok = $right === $left;
        $matches[$left] = $ok;
        $this->update($round, [
            'matches' => $matches,
            'done' => count($matches) >= $this->countOf($round),
        ]);

        $text = $this->pairs($round)[$right]['right']['text'];
        $this->record($round, "pair:{$left}", $text, $this->norm($text), $ok, $ok ? $this->points('pair') : 0);
    }

    public function finish(PlayRound $round): void
    {
        $this->assertOpen($round);
        $this->update($round, ['done' => true]);
    }

    public function view(PlayRound $round): array
    {
        $pairs = $this->pairs($round);
        $matches = $this->matches($round);
        $tokens = $this->tokens($round);
        $done = (bool) $round->state['done'];

        $left = [];
        foreach ($pairs as $i => $pair) {
            $result = $matches[$i] ?? null;
            $left[] = [
                'id' => $i,
                'text' => $pair['left']['text'],
                'result' => $result === true ? 'ok' : ($result === false || $done ? 'miss' : null),
            ];
        }

        $right = array_map(fn (int $i) => [
            'id' => $tokens[$i],
            'text' => $pairs[$i]['right']['text'],
            // The left item it is correctly linked to: the player already knows that pairing.
            'linked' => ($matches[$i] ?? null) === true ? $i : null,
        ], $round->round->payload['right_order']);

        return [
            'title' => $this->puzzle($round)->content['title'],
            'left' => $left,
            'right' => $right,
            'remaining' => $this->countOf($round) - count($matches),
            'done' => $done,
            'solution' => $done ? (object) $tokens : null,
            ...$this->clock($round),
        ];
    }

    public function score(PlayRound $round): int
    {
        return count(array_filter($this->matches($round))) * $this->points('pair');
    }

    public function max(): int
    {
        return config('game.connections.pairs') * $this->points('pair');
    }

    public function maxFor(PlayRound $round): int
    {
        return $this->countOf($round) * $this->points('pair');
    }

    public function isCompleted(PlayRound $round): bool
    {
        return (bool) $round->state['done'];
    }

    protected function expire(PlayRound $round): void
    {
        $this->update($round, ['done' => true]);
    }

    /** The number of pairs of a stored round. */
    private function countOf(PlayRound $round): int
    {
        return count($round->round->payload['right_order']);
    }

    /**
     * One category of the published puzzles, drawn evenly, as the restriction of the puzzle pick; the puzzles without a
     * category are one group. The categories are those left without the puzzles in $avoid, so one whose only puzzle is
     * avoided drops out; when that leaves none, they are read from all puzzles. Null when there is no puzzle at all.
     *
     * @param  list<int>  $avoid
     * @return (Closure(Builder<Puzzle>): mixed)|null
     */
    private function drawCategory(?Scope $scope, array $avoid): ?Closure
    {
        $categories = fn (array $without): array => $this->eligiblePuzzles($scope, $without)
            ->toBase()
            ->distinct()
            ->pluck('category')
            ->all();

        $groups = $categories($avoid);
        if ($groups === [] && $avoid !== []) {
            $groups = $categories([]);
        }
        if ($groups === []) {
            return null;
        }
        $group = $groups[(new Randomizer)->getInt(0, count($groups) - 1)];

        return $group === null
            ? fn (Builder $query) => $query->whereNull('category')
            : fn (Builder $query) => $query->where('category', $group);
    }

    private function norm(string $text): string
    {
        return TextNormalizer::norm($text);
    }

    private function assertOpen(PlayRound $round): void
    {
        if ($round->state['done']) {
            throw RoundActionException::conflict('The round is over.');
        }
    }

    /**
     * @return array<int, bool>
     */
    private function matches(PlayRound $round): array
    {
        $matches = [];
        foreach ($round->state['matches'] as $i => $ok) {
            $matches[(int) $i] = (bool) $ok;
        }

        return $matches;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(PlayRound $round): array
    {
        $tokens = [];
        foreach ($round->round->secret['tokens'] as $i => $token) {
            $tokens[(int) $i] = $token;
        }

        return $tokens;
    }

    /**
     * @return list<array{left: array{text: string, entity_id: int|null}, right: array{text: string, entity_id: int|null}}>
     */
    private function pairs(PlayRound $round): array
    {
        return $this->puzzle($round)->solution['pairs'];
    }
}
