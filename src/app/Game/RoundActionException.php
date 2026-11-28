<?php

namespace App\Game;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A game action the rules do not allow. conflict(): the round is not in a state for it (409).
 * invalid(): the input itself is not acceptable (422). The message is shown to the player.
 */
class RoundActionException extends Exception
{
    public function __construct(string $message, private readonly int $status)
    {
        parent::__construct($message);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 409);
    }

    public static function invalid(string $message): self
    {
        return new self($message, 422);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status);
    }
}
