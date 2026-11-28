<?php

namespace App\Enums;

/** Where a puzzle came from. */
enum PuzzleSource: string
{
    case Seed = 'seed';
    case Authored = 'authored';
    case Generated = 'generated';
}
