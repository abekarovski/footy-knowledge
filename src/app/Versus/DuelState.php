<?php

namespace App\Versus;

use App\Enums\DuelStatus;
use App\Game\Rounds\Rounds;
use App\Models\Duel;
use App\Models\Play;
use App\Models\PlayRound;

/**
 * A duel as one of its players sees it: the only builder of the duel payload, for HTTP and for the broadcast. Hand-built
 * scalars from plays.total_score, plays.finished_at, play_rounds.score, play_rounds.finished_at, the duel's own
 * columns and the players' names. It never reads play_rounds.state, guesses, rounds.payload or rounds.secret, so no
 * answer, guess or round state can reach the other player (and a deleted player's play, which has none, reads the same).
 */
final class DuelState
{
    /**
     * @return array{id: int, game_id: int, status: string, started_at_ms: int|null, finish_deadline_at_ms: int|null, finished_at_ms: int|null, me: array<string, mixed>, opponent: array<string, mixed>, result: array{outcome: string, reason: string|null, winner_id: int|null, forfeited_by: int|null}|null}
     */
    public static function for(Duel $duel, int $viewerId): array
    {
        $otherId = $duel->otherPlayer($viewerId);
        $plays = Play::query()->where('round_set_id', $duel->round_set_id)->get(['id', 'user_id', 'total_score', 'finished_at'])->keyBy('user_id');
        /** @var array<int, list<PlayRound>> $rounds */
        $rounds = [];
        foreach (PlayRound::query()->whereIn('play_id', $plays->pluck('id'))->with('round:id,game')->get(['id', 'play_id', 'round_id', 'score', 'finished_at']) as $round) {
            $rounds[$round->play_id][] = $round;
        }

        $names = [$duel->challenger_id => $duel->challenger->name, $duel->opponent_id => $duel->opponent->name];
        $side = fn (int $userId): array => self::side($duel, $userId, $names[$userId] ?? '', $plays->get($userId), $rounds);

        $finished = $duel->status === DuelStatus::Finished;

        return [
            'id' => $duel->id,
            'game_id' => (int) $plays->get($viewerId)?->id,
            'status' => $duel->status->value,
            'started_at_ms' => $duel->started_at?->getTimestampMs(),
            'finish_deadline_at_ms' => $duel->finish_deadline_at?->getTimestampMs(),
            'finished_at_ms' => $duel->finished_at?->getTimestampMs(),
            'me' => $side($viewerId),
            'opponent' => $side($otherId),
            'result' => $finished ? [
                'outcome' => Outcome::for($duel, $viewerId)->value,
                'reason' => $duel->end_reason?->value,
                'winner_id' => $duel->winner_id,
                'forfeited_by' => $duel->forfeited_by,
            ] : null,
        ];
    }

    /**
     * @param  array<int, list<PlayRound>>  $rounds  by play id
     * @return array{id: int, name: string, total: int, finished: bool, away_until_ms: int|null, rounds: array<string, array{score: int, max: int, completed: bool}>}
     */
    private static function side(Duel $duel, int $userId, string $name, ?Play $play, array $rounds): array
    {
        $byGame = [];
        foreach ($play === null ? [] : ($rounds[$play->id] ?? []) as $round) {
            $byGame[$round->round->game->value] = $round;
        }

        $perRound = [];
        foreach (Rounds::all() as $handler) {
            /** @var PlayRound|null $round */
            $round = $byGame[$handler->game()->value] ?? null;
            $perRound[$handler->key()] = [
                'score' => $round === null ? 0 : $round->score,
                'max' => $handler->max(),
                'completed' => $round !== null && $round->finished_at !== null,
            ];
        }

        return [
            'id' => $userId,
            'name' => $name,
            'total' => $play === null ? 0 : $play->total_score,
            'finished' => $play !== null && $play->finished_at !== null,
            'away_until_ms' => $duel->isActive() ? $duel->awayUntil($userId)?->getTimestampMs() : null,
            'rounds' => $perRound,
        ];
    }
}
