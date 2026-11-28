<?php

namespace App\Models;

use Database\Factories\StepPuzzleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property list<string> $aliases
 * @property list<string> $clues
 */
#[Fillable(['answer', 'aliases', 'clues'])]
class StepPuzzle extends Model
{
    /** @use HasFactory<StepPuzzleFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'clues' => 'array',
        ];
    }
}
