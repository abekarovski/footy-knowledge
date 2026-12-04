<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Models\Play;
use App\Models\PlayRound;
use LogicException;

/**
 * The five round handlers, in the order a game plays them.
 */
final class Rounds
{
    /** @var list<class-string<Round>> */
    private const array ORDER = [
        LongestWordRound::class,
        ConnectionsRound::class,
        QuickfireRound::class,
        StepsRound::class,
        AssociationsRound::class,
    ];

    /**
     * @return list<Round>
     */
    public static function all(): array
    {
        return array_map(fn (string $class) => app($class), self::ORDER);
    }

    public static function for(Game $game): Round
    {
        foreach (self::all() as $handler) {
            if ($handler->game() === $game) {
                return $handler;
            }
        }

        throw new LogicException("No round handler for {$game->value}.");
    }

    /** The handler with this API key, or null for an unknown key. */
    public static function forKey(string $key): ?Round
    {
        foreach (self::all() as $handler) {
            if ($handler->key() === $key) {
                return $handler;
            }
        }

        return null;
    }

    /** The maximum of a new five-game match. */
    public static function maxTotal(): int
    {
        return array_sum(array_map(fn (Round $r) => $r->max(), self::all()));
    }

    /** The maximum of a stored play: the sum of its rounds' own maxima. Needs playRounds.round loaded. */
    public static function maxOf(Play $play): int
    {
        return array_sum($play->playRounds->map(fn (PlayRound $round) => self::for($round->round->game)->maxFor($round))->all());
    }
}
