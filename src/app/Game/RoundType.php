<?php

namespace App\Game;

use App\Game\Rounds\AssociationsRound;
use App\Game\Rounds\ConnectionsRound;
use App\Game\Rounds\LongestWordRound;
use App\Game\Rounds\QuickfireRound;
use App\Game\Rounds\Round;
use App\Game\Rounds\StepsRound;

/**
 * The five games, in the order they are played.
 */
enum RoundType: string
{
    case LongestWord = 'longest_word';
    case Connections = 'connections';
    case Quickfire = 'quickfire';
    case Steps = 'steps';
    case Associations = 'associations';

    /**
     * @return class-string<Round>
     */
    public function roundClass(): string
    {
        return match ($this) {
            self::LongestWord => LongestWordRound::class,
            self::Connections => ConnectionsRound::class,
            self::Quickfire => QuickfireRound::class,
            self::Steps => StepsRound::class,
            self::Associations => AssociationsRound::class,
        };
    }

    public function round(): Round
    {
        return app($this->roundClass());
    }
}
