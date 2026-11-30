<?php

namespace App\Enums;

/** An invite is open (pending) until it is answered, withdrawn by the challenger or expires. */
enum DuelInviteStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
}
