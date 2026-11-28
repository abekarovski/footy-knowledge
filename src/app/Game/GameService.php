<?php

namespace App\Game;

use App\Models\Game;
use App\Models\GameRound;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class GameService
{
    /**
     * Starts a new game with fresh content for every round. A game still in progress is finished first, with the
     * score it has: a player has at most one game in progress.
     */
    public function start(User $user): Game
    {
        return DB::transaction(function () use ($user) {
            // Serializes concurrent starts of the same player.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $current = $user->games()->where('status', GameStatus::InProgress)->lockForUpdate()->first();
            if ($current) {
                $this->markFinished($current);
            }

            $game = $user->games()->create(['status' => GameStatus::InProgress, 'total_score' => 0]);
            foreach (RoundType::cases() as $type) {
                $start = $type->round()->start();
                $game->rounds()->create([
                    'type' => $type,
                    'content' => $start['content'],
                    'state' => $start['state'],
                    'score' => 0,
                ]);
            }

            return $game->load('rounds');
        });
    }

    public function current(User $user): ?Game
    {
        $game = $user->games()->where('status', GameStatus::InProgress)->latest()->first();

        return $game ? $this->refresh($game) : null;
    }

    /**
     * Applies time-based changes (Longest Word's clock running out) before the game is shown.
     */
    public function refresh(Game $game): Game
    {
        if ($game->isFinished()) {
            return $game->load('rounds');
        }

        DB::transaction(function () use ($game) {
            $locked = Game::query()->lockForUpdate()->findOrFail($game->id);
            if ($locked->isFinished()) {
                return;
            }
            $changed = false;
            foreach ($locked->rounds()->lockForUpdate()->get() as $round) {
                if ($round->type->round()->tick($round)) {
                    $this->syncRound($round);
                    $round->save();
                    $changed = true;
                }
            }
            if ($changed) {
                $this->syncGame($locked);
            }
        });

        return $game->refresh()->load('rounds');
    }

    public function finish(Game $game): Game
    {
        DB::transaction(function () use ($game) {
            $locked = Game::query()->lockForUpdate()->findOrFail($game->id);
            if (! $locked->isFinished()) {
                $this->markFinished($locked);
            }
        });

        return $game->refresh()->load('rounds');
    }

    /**
     * Runs one player action on one round, under a lock. A refused action (RoundActionException) still keeps
     * what the clock changed before it, then reaches the player as an error.
     *
     * @param  Closure(GameRound): void  $action
     */
    public function act(Game $game, RoundType $type, Closure $action): Game
    {
        $refused = null;

        DB::transaction(function () use ($game, $type, $action, &$refused) {
            $locked = Game::query()->lockForUpdate()->findOrFail($game->id);
            if ($locked->isFinished()) {
                throw RoundActionException::conflict('This game is finished. Start a new one.');
            }
            $round = $locked->rounds()->where('type', $type)->lockForUpdate()->firstOrFail();

            $type->round()->tick($round);
            try {
                $action($round);
            } catch (RoundActionException $e) {
                $refused = $e;
            }

            $this->syncRound($round);
            $round->save();
            $this->syncGame($locked);
        });

        if ($refused) {
            throw $refused;
        }

        return $game->refresh()->load('rounds');
    }

    public function maxTotal(): int
    {
        return array_sum(array_map(fn (RoundType $t) => $t->round()->max(), RoundType::cases()));
    }

    private function syncRound(GameRound $round): void
    {
        $handler = $round->type->round();
        $round->score = $handler->score($round);
        if ($round->completed_at === null && $handler->isCompleted($round)) {
            $round->completed_at = now()->toImmutable();
        }
    }

    /** Total from the rounds; the game finishes on its own once all five rounds are completed. */
    private function syncGame(Game $game): void
    {
        $rounds = $game->rounds()->get();
        $game->total_score = (int) $rounds->sum('score');
        if ($rounds->count() === count(RoundType::cases()) && $rounds->every(fn (GameRound $r) => $r->completed_at !== null)) {
            $game->status = GameStatus::Finished;
            $game->finished_at = now()->toImmutable();
        }
        $game->save();
    }

    private function markFinished(Game $game): void
    {
        $game->total_score = (int) $game->rounds()->sum('score');
        $game->status = GameStatus::Finished;
        $game->finished_at = now()->toImmutable();
        $game->save();
    }
}
