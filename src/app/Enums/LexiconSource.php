<?php

namespace App\Enums;

/** Where a Longest Word word came from. */
enum LexiconSource: string
{
    case Seed = 'seed';
    case Term = 'term';
    case Entity = 'entity';
    case Suggestion = 'suggestion';
}
