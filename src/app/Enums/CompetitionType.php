<?php

namespace App\Enums;

/** Kind of competition. */
enum CompetitionType: string
{
    case League = 'league';
    case Cup = 'cup';
    case Continental = 'continental';
    case International = 'international';
    case Award = 'award';
}
