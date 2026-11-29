<?php

namespace App\Enums;

/** Kind of catalogue entity; each has its own child table. */
enum EntityKind: string
{
    case Person = 'person';
    case Club = 'club';
    case Nation = 'nation';
    case Stadium = 'stadium';
    case Competition = 'competition';
    case Edition = 'edition';
    case NationalTeam = 'national_team';
}
