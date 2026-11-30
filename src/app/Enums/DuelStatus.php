<?php

namespace App\Enums;

/** Duel lifecycle: a duels row exists once an invite is accepted. Pending and declined invites live on duel_invites. */
enum DuelStatus: string
{
    case Active = 'active';
    case Finished = 'finished';
}
