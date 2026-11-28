<?php

namespace App\Enums;

/** Duel lifecycle. */
enum DuelStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Finished = 'finished';
    case Declined = 'declined';
    case Abandoned = 'abandoned';
}
