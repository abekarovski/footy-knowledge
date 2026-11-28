<?php

namespace App\Enums;

/** What a round set is played as: one play (solo), two (duel) or one per user (daily). */
enum RoundSetKind: string
{
    case Solo = 'solo';
    case Duel = 'duel';
    case Daily = 'daily';
}
