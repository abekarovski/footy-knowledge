<?php

namespace App\Enums;

/** How a duel ended. Completed: both players finished. Deadline: the finish deadline passed. */
enum DuelEndReason: string
{
    case Completed = 'completed';
    case Deadline = 'deadline';
    case Forfeit = 'forfeit';
    case Disconnect = 'disconnect';
    case Abandoned = 'abandoned';
}
