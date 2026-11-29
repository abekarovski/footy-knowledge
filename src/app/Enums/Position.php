<?php

namespace App\Enums;

/** A player's position group (people.position), resolved from Wikidata's P413 by catalogue:fetch. */
enum Position: string
{
    case Goalkeeper = 'goalkeeper';
    case Defender = 'defender';
    case Midfielder = 'midfielder';
    case Forward = 'forward';
}
