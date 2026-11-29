<?php

namespace App\Enums;

/** Men's or women's national team (national_teams.gender). */
enum TeamGender: string
{
    case Men = 'men';
    case Women = 'women';
}
