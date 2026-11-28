<?php

namespace App\Game\Rounds;

use App\Game\RoundType;
use App\Models\GameRound;

/**
 * One of the five games. start() picks the content and the empty state, the action methods of each subclass
 * change the state (and throw RoundActionException when the rules say no), view() is everything the player
 * may see right now and never an answer before it is revealed.
 */
abstract class Round
{
    abstract public function type(): RoundType;

    /**
     * @return array{content: array<string, mixed>, state: array<string, mixed>}
     */
    abstract public function start(): array;

    /**
     * @return array<string, mixed>
     */
    abstract public function view(GameRound $round): array;

    abstract public function score(GameRound $round): int;

    abstract public function max(): int;

    abstract public function isCompleted(GameRound $round): bool;

    /**
     * Time-based changes (Longest Word's clock). Returns true when the state changed.
     */
    public function tick(GameRound $round): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    protected function update(GameRound $round, array $changes): void
    {
        $round->state = array_replace($round->state, $changes);
    }

    protected function points(string $key): mixed
    {
        return config('game.points.'.$key);
    }
}
