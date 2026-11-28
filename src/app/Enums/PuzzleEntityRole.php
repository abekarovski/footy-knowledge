<?php

namespace App\Enums;

/** Role of an entity in a puzzle (puzzle_entities, derived from the solution). */
enum PuzzleEntityRole: string
{
    case Answer = 'answer';
    case Clue = 'clue';
    case Option = 'option';
    case Left = 'left';
    case Right = 'right';
}
