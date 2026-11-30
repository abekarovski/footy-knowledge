<?php

namespace App\Versus;

use App\Enums\DuelEndReason;
use App\Models\Duel;

/**
 * How a finished duel ended for one player. The first rule that applies wins: abandoned; the player forfeited (a
 * Forfeit, a reconnect timeout and an account deletion all store forfeited_by); the player won; nobody won (a draw);
 * otherwise a loss.
 */
enum Outcome: string
{
    case Win = 'win';
    case Loss = 'loss';
    case Draw = 'draw';
    case Forfeit = 'forfeit';
    case Abandoned = 'abandoned';

    public static function for(Duel $duel, int $userId): self
    {
        return match (true) {
            $duel->end_reason === DuelEndReason::Abandoned => self::Abandoned,
            $duel->forfeited_by === $userId => self::Forfeit,
            $duel->winner_id === $userId => self::Win,
            $duel->winner_id === null => self::Draw,
            default => self::Loss,
        };
    }
}
