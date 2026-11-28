<?php

namespace App\Puzzles;

use App\Models\Puzzle;
use LogicException;

/** A round already uses the puzzle: its content and solution can't change. Save the edit as a new puzzle. */
class PuzzleLockedException extends LogicException
{
    public function __construct(public readonly Puzzle $puzzle)
    {
        parent::__construct("Puzzle {$puzzle->id} is used by a round; save the edit as a new puzzle with supersedes_id and retire this one.");
    }
}
