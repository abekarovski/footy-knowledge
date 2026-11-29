<?php

namespace App\Enums;

/**
 * What a round set is played as: one play of the five-game match (solo, the API's mode "match"), one play of one
 * game on its own (single, mode "single"), two plays (duel) or one per user (daily).
 */
enum RoundSetKind: string
{
    case Solo = 'solo';
    case Single = 'single';
    case Duel = 'duel';
    case Daily = 'daily';
}
