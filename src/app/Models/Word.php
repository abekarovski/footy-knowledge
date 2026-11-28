<?php

namespace App\Models;

use Database\Factories\WordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['word'])]
class Word extends Model
{
    /** @use HasFactory<WordFactory> */
    use HasFactory;

    public $timestamps = false;
}
