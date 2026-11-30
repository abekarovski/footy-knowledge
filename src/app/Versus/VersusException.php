<?php

namespace App\Versus;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A versus request the rules refuse. Reaches the player as JSON `{message, reason?}` with the status, the same shape
 * as App\Game\RoundActionException. The message is shown to the player.
 */
class VersusException extends Exception
{
    public function __construct(string $message, private readonly int $status, private readonly ?string $reason = null)
    {
        parent::__construct($message);
    }

    public static function noPlayer(): self
    {
        return new self('No player found.', 404);
    }

    public static function self(): self
    {
        return new self('You cannot challenge yourself.', 422);
    }

    public static function inBattle(): self
    {
        return new self('You are in a battle.', 409);
    }

    public static function waiting(): self
    {
        return new self('You already have a challenge waiting.', 409);
    }

    public static function opponentInBattle(string $name): self
    {
        return new self("{$name} is in a battle.", 409, 'battle');
    }

    public static function busy(string $name): self
    {
        return new self("{$name} is busy.", 409, 'busy');
    }

    public static function offline(string $name): self
    {
        return new self("{$name} is offline.", 409, 'offline');
    }

    public static function closed(): self
    {
        return new self('This challenge is no longer open.', 409);
    }

    public static function noBattle(): self
    {
        return new self('No battle in progress.', 404);
    }

    public static function over(): self
    {
        return new self('This battle is over.', 409);
    }

    public static function forbidden(): self
    {
        return new self('This action is unauthorized.', 403);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public function render(): JsonResponse
    {
        return response()->json(
            $this->reason === null ? ['message' => $this->getMessage()] : ['message' => $this->getMessage(), 'reason' => $this->reason],
            $this->status,
        );
    }
}
