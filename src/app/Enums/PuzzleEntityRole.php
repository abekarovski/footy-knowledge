<?php

namespace App\Enums;

/**
 * Role of an entity in a puzzle (puzzle_entities, derived from the puzzle's solution, context_id and tags). context is
 * the competition, edition, club or national team the puzzle is about; tag is an entity the puzzle involves.
 */
enum PuzzleEntityRole: string
{
    case Answer = 'answer';
    case Clue = 'clue';
    case Option = 'option';
    case Left = 'left';
    case Right = 'right';
    case Context = 'context';
    case Tag = 'tag';
}
