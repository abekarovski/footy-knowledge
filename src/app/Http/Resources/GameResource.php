<?php

namespace App\Http\Resources;

use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Models\Play;
use App\Models\PlayRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A solo game (a play) as the player may see it: a five-game match (mode match) or a single play of one game (mode
 * single), with the rounds it has in play order. Every action returns this, and the client replaces its state with
 * it. Reads the play with GameService::WITH loaded.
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
        $max = 0;
        foreach (Rounds::all() as $handler) {
            /** @var PlayRound|null $round */
            $round = $this->playRounds->first(fn (PlayRound $r) => $r->round->game === $handler->game());
            if ($round === null) {
                continue;
            }
            $max += $handler->max();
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
            'max' => $max,
            'mode' => $this->roundSet->kind === RoundSetKind::Single ? 'single' : 'match',
            'finished_at' => $this->finished_at?->toIso8601String(),
            // Server clock in epoch ms, so the client can run Longest Word's clock against play_ends_at.
            'now' => now()->getTimestampMs(),
            'rounds' => $rounds,
        ];
    }
}
