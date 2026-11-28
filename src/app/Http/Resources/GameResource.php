<?php

namespace App\Http\Resources;

use App\Game\GameService;
use App\Game\RoundType;
use App\Models\Game;
use App\Models\GameRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The whole game as the player may see it. Every action returns this, and the client replaces its state with it.
 *
 * @mixin Game
 */
class GameResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rounds = [];
        foreach (RoundType::cases() as $type) {
            /** @var GameRound $round */
            $round = $this->rounds->firstOrFail('type', $type);
            $handler = $type->round();
            $rounds[$type->value] = [
                'score' => $round->score,
                'max' => $handler->max(),
                'completed' => $round->completed_at !== null,
                'view' => $handler->view($round),
            ];
        }

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'total' => $this->total_score,
            'max' => app(GameService::class)->maxTotal(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            // Server clock in epoch ms, so the client can run Longest Word's clock against play_ends_at.
            'now' => now()->getTimestampMs(),
            'rounds' => $rounds,
        ];
    }
}
