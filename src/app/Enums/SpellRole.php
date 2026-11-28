<?php

namespace App\Enums;

/** What a person did at a club during a spell. */
enum SpellRole: string
{
    case Player = 'player';
    case Coach = 'coach';
}
