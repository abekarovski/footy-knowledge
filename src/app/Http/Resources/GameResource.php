<?php

namespace App\Http\Resources;

use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Models\Duel;
use App\Models\Play;
use App\Models\PlayRound;
use App\Versus\DuelState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A game (a play) as the player may see it: a five-game match (mode match), a single play of one game (mode single) or
 * the player's side of a versus battle (mode versus, with the battle's state under `versus`), with the rounds it has in
 * play order. Every action returns this, and the client replaces its state with it. Reads the play with
 * GameService::WITH loaded.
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
            $roundMax = $handler->maxFor($round);
            $max += $roundMax;
            $rounds[$handler->key()] = [
                'score' => $round->score,
                'max' => $roundMax,
                'completed' => $round->finished_at !== null,
                'view' => $handler->view($round),
            ];
        }

        $kind = $this->roundSet->kind;

        $game = [
            'id' => $this->id,
            'status' => $this->isFinished() ? 'finished' : 'in_progress',
            'total' => $this->total_score,
            'max' => $max,
            'mode' => match ($kind) {
                RoundSetKind::Single => 'single',
                RoundSetKind::Duel => 'versus',
                default => 'match',
            },
            'finished_at' => $this->finished_at?->toIso8601String(),
            // Server clock in epoch ms, so the client can run Longest Word's clock against play_ends_at.
            'now' => now()->getTimestampMs(),
            'rounds' => $rounds,
        ];

        if ($kind === RoundSetKind::Duel) {
            $duel = Duel::query()->with(['challenger', 'opponent'])->where('round_set_id', $this->round_set_id)->first();
            if ($duel !== null) {
                $game['versus'] = DuelState::for($duel, $this->user_id);
            }
        }

        return $game;
    }
}
