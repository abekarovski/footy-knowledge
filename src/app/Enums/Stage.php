<?php

namespace App\Enums;

/** The furthest stage a team reached in an edition (edition_teams.stage). */
enum Stage: string
{
    case Group = 'group';
    case RoundOf32 = 'round_of_32';
    case RoundOf16 = 'round_of_16';
    case QuarterFinal = 'quarter_final';
    case SemiFinal = 'semi_final';
    case Final = 'final';
}
