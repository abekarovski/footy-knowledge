<?php

namespace App\Enums;

/** Review state of a player-suggested word. */
enum SuggestionStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
