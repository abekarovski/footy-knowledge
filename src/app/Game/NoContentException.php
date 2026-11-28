<?php

namespace App\Game;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A game cannot be started because a content table has nothing usable (the seeder has not run). */
class NoContentException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 503);
    }
}
