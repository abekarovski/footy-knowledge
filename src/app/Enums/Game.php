<?php

namespace App\Enums;

/** The five games. Puzzles and rounds belong to one. */
enum Game: string
{
    case Connections = 'connections';
    case Quickfire = 'quickfire';
    case StepByStep = 'step_by_step';
    case Associations = 'associations';
    case LongestWord = 'longest_word';
}
