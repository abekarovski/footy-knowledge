<?php

namespace App\Game;

enum GameStatus: string
{
    case InProgress = 'in_progress';
    case Finished = 'finished';
}
