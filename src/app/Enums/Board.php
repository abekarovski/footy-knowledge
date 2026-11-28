<?php

namespace App\Enums;

/** Leaderboard period. */
enum Board: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case AllTime = 'all_time';
}
