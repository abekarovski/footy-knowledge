<?php

namespace App\Game\Rounds;

use App\Game\NoContentException;
use App\Game\RoundActionException;
use App\Game\RoundType;
use App\Models\ConnectionPair;
use App\Models\ConnectionSet;
use App\Models\GameRound;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Random\Randomizer;

/**
 * Connections: 10 pairs, the right column shuffled. Pick a left item, then a right one: one try per left item,
 * 2 points a correct link. Finish ends the round and counts every unlinked item as missed.
 *
 * Left items are identified by their position (0-9). Right items get a random token per game, so neither their
 * ids nor their order give the pairing away.
 *
 * content: set_id, order (positions in the order the right column shows them), tokens (position => token).
 * state: matches (left position => true|false), done.
 */
class ConnectionsRound extends Round
{
    /** @var array<int, Collection<int, ConnectionPair>> */
    private array $pairs = [];

    public function type(): RoundType
    {
        return RoundType::Connections;
    }

    public function start(): array
    {
        $count = $this->count();
        $set = ConnectionSet::query()->has('pairs', '=', $count)->inRandomOrder()->first()
            ?? throw new NoContentException("No connection set with {$count} pairs: run the database seeder.");

        $tokens = [];
        foreach (range(0, $count - 1) as $position) {
            $tokens[$position] = Str::random(12);
        }

        return [
            'content' => [
                'set_id' => $set->id,
                'order' => (new Randomizer)->shuffleArray(range(0, $count - 1)),
                'tokens' => $tokens,
            ],
            'state' => ['matches' => [], 'done' => false],
        ];
    }

    public function match(GameRound $round, int $left, string $rightToken): void
    {
        $this->assertOpen($round);
        $matches = $this->matches($round);
        if (! array_key_exists($left, $this->tokens($round))) {
            throw RoundActionException::invalid('Unknown item on the left.');
        }
        if (array_key_exists($left, $matches)) {
            throw RoundActionException::conflict('That item has already been played.');
        }
        $right = array_search($rightToken, $this->tokens($round), true);
        if ($right === false) {
            throw RoundActionException::invalid('Unknown item on the right.');
        }
        if (($matches[$right] ?? null) === true) {
            throw RoundActionException::conflict('That item is already linked.');
        }

        $matches[$left] = $right === $left;
        $this->update($round, [
            'matches' => $matches,
            'done' => count($matches) >= $this->count(),
        ]);
    }

    public function finish(GameRound $round): void
    {
        $this->assertOpen($round);
        $this->update($round, ['done' => true]);
    }

    public function view(GameRound $round): array
    {
        $pairs = $this->pairs($round);
        $matches = $this->matches($round);
        $tokens = $this->tokens($round);
        $done = (bool) $round->state['done'];

        $left = $pairs->map(function (ConnectionPair $pair) use ($matches, $done) {
            $result = $matches[$pair->position] ?? null;

            return [
                'id' => $pair->position,
                'text' => $pair->left,
                'result' => $result === true ? 'ok' : ($result === false || $done ? 'miss' : null),
            ];
        })->values()->all();

        $right = array_map(fn (int $position) => [
            'id' => $tokens[$position],
            'text' => $pairs[$position]->right,
            // The left item it is correctly linked to: the player already knows that pairing.
            'linked' => ($matches[$position] ?? null) === true ? $position : null,
        ], $round->content['order']);

        return [
            'title' => ConnectionSet::query()->findOrFail($round->content['set_id'])->title,
            'left' => $left,
            'right' => $right,
            'remaining' => $this->count() - count($matches),
            'done' => $done,
            'solution' => $done ? (object) $tokens : null,
        ];
    }

    public function score(GameRound $round): int
    {
        return count(array_filter($this->matches($round), fn (bool $ok) => $ok)) * $this->points('pair');
    }

    public function max(): int
    {
        return $this->count() * $this->points('pair');
    }

    public function isCompleted(GameRound $round): bool
    {
        return (bool) $round->state['done'];
    }

    private function count(): int
    {
        return config('game.connections.pairs');
    }

    private function assertOpen(GameRound $round): void
    {
        if ($round->state['done']) {
            throw RoundActionException::conflict('The round is over.');
        }
    }

    /**
     * @return array<int, bool>
     */
    private function matches(GameRound $round): array
    {
        $matches = [];
        foreach ($round->state['matches'] as $position => $ok) {
            $matches[(int) $position] = (bool) $ok;
        }

        return $matches;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(GameRound $round): array
    {
        $tokens = [];
        foreach ($round->content['tokens'] as $position => $token) {
            $tokens[(int) $position] = $token;
        }

        return $tokens;
    }

    /**
     * @return Collection<int, ConnectionPair> keyed by position
     */
    private function pairs(GameRound $round): Collection
    {
        $setId = $round->content['set_id'];

        return $this->pairs[$setId] ??= ConnectionPair::query()
            ->where('connection_set_id', $setId)->orderBy('position')->get()->keyBy('position');
    }
}
