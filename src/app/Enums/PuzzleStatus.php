<?php

namespace App\Enums;

/** Puzzle lifecycle. Only published puzzles go into rounds; an edited published puzzle becomes retired. */
enum PuzzleStatus: string
{
    case Draft = 'draft';
    case Review = 'review';
    case Published = 'published';
    case Retired = 'retired';
}
