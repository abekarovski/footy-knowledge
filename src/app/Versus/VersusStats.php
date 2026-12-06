<?php

namespace App\Versus;

use App\Enums\DuelEndReason;
use App\Enums\DuelStatus;
use App\Models\Duel;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A player's figures over their finished battles. A forfeit and a reconnect timeout are a loss for the player who
 * left; an abandoned battle counts in none of them. Reads only.
 */
final class VersusStats
{
    /**
     * Battles played, won, drawn and lost, and the points the player scored in them.
     *
     * @return array{played: int, won: int, drawn: int, lost: int, points: int}
     */
    public function totals(User $user): array
    {
        $rows = $this->counted($user)
            ->get([DB::raw('duels.winner_id as winner_id'), DB::raw('plays.total_score as total_score')]);

        return [...$this->tally($rows, $user->id), 'points' => (int) $rows->sum('total_score')];
    }

    /**
     * Battles played, won, drawn and lost by the player against one opponent only, counted as `totals()` counts them.
     *
     * @return array{played: int, won: int, drawn: int, lost: int}
     */
    public function headToHead(User $user, int $opponentId): array
    {
        $rows = $this->counted($user)
            ->betweenPlayers($user->id, $opponentId)
            ->get([DB::raw('duels.winner_id as winner_id')]);

        return $this->tally($rows, $user->id);
    }

    /**
     * How the player's last battles ended, newest first.
     *
     * @return list<string> Outcome values; never `abandoned`, those battles are not counted
     */
    public function form(User $user, int $limit = 5): array
    {
        return array_values($this->counted($user)
            ->orderByDesc('duels.finished_at')
            ->orderByDesc('duels.id')
            ->limit($limit)
            ->get(['duels.*'])
            ->map(fn (Duel $duel) => Outcome::for($duel, $user->id)->value)
            ->all());
    }

    /**
     * @param  Collection<int, Duel>  $rows  counted battles with their `winner_id`
     * @return array{played: int, won: int, drawn: int, lost: int}
     */
    private function tally(Collection $rows, int $userId): array
    {
        $played = $rows->count();
        $won = $rows->where('winner_id', $userId)->count();
        $drawn = $rows->whereNull('winner_id')->count();

        return ['played' => $played, 'won' => $won, 'drawn' => $drawn, 'lost' => $played - $won - $drawn];
    }

    /**
     * The battles that count: finished, not abandoned, joined to the player's own play.
     *
     * @return Builder<Duel>
     */
    private function counted(User $user): Builder
    {
        return Duel::query()
            ->join('plays', fn ($join) => $join->on('plays.round_set_id', '=', 'duels.round_set_id')->where('plays.user_id', '=', $user->id))
            ->where('duels.status', DuelStatus::Finished)
            ->where('duels.end_reason', '!=', DuelEndReason::Abandoned)
            ->involving($user->id);
    }
}
