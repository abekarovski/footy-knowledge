<?php

namespace App\Http\Resources;

use App\Game\Rounds\Rounds;
use App\Models\Play;
use App\Models\PlayRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A solo game (a play) as the player may see it. Every action returns this, and the client replaces its state
 * with it.
 *
 * @mixin Play
 */
class GameResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rounds = [];
        foreach (Rounds::all() as $handler) {
            /** @var PlayRound $round */
            $round = $this->playRounds->firstOrFail(fn (PlayRound $r) => $r->round->game === $handler->game());
            $rounds[$handler->key()] = [
                'score' => $round->score,
                'max' => $handler->max(),
                'completed' => $round->finished_at !== null,
                'view' => $handler->view($round),
            ];
        }

        return [
            'id' => $this->id,
            'status' => $this->isFinished() ? 'finished' : 'in_progress',
            'total' => $this->total_score,
            'max' => Rounds::maxTotal(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            // Server clock in epoch ms, so the client can run Longest Word's clock against play_ends_at.
            'now' => now()->getTimestampMs(),
            'rounds' => $rounds,
        ];
    }
}
