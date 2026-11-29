<?php

namespace App\Enums;

/**
 * Role of an entity in a puzzle (puzzle_entities, derived from the solution and the puzzle's context_id). context is
 * the competition, edition, club or national team the puzzle is about.
 */
enum PuzzleEntityRole: string
{
    case Answer = 'answer';
    case Clue = 'clue';
    case Option = 'option';
    case Left = 'left';
    case Right = 'right';
    case Context = 'context';
}
