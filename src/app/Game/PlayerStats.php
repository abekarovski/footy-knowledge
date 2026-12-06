<?php

namespace App\Game;

use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Game\Rounds\Rounds;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The player's stats beyond the three match values: accuracy per game over finished matches and single plays, plays,
 * best and average score per game over finished matches, the histogram of the finished match totals and the
 * percentile of the best one. Reads only, and answers only counts, scores and bounds.
 */
final class PlayerStats
{
    private const int BUCKET = 10;

    /** The lowest total of a match: every Quickfire question answered wrong. */
    public static function minTotal(): int
    {
        return config('game.quickfire.questions') * config('game.points.quickfire_wrong');
    }

    /**
     * Buckets of 10 points from 0 up to $max, the last one cut at $max; one bucket from $min to -1 before them when
     * $min is negative.
     *
     * @return list<array{from: int, to: int}>
     */
    public static function buckets(int $min, int $max): array
    {
        $buckets = $min < 0 ? [['from' => $min, 'to' => -1]] : [];
        for ($from = 0; $from <= $max; $from += self::BUCKET) {
            $buckets[] = ['from' => $from, 'to' => min($from + self::BUCKET - 1, $max)];
        }

        return $buckets;
    }

    /**
     * The index of the bucket that holds the total. A total below the first bucket counts in the first, one above the
     * last in the last (a match stored with a larger maximum than a new one has).
     *
     * @param  list<array{from: int, to: int}>  $buckets
     */
    public static function bucketOf(int $total, array $buckets): int
    {
        foreach ($buckets as $index => $bucket) {
            if ($total <= $bucket['to']) {
                return $index;
            }
        }

        return count($buckets) - 1;
    }

    /**
     * Played, best and average total over the player's finished matches (the rule of `GET /api/me/stats`); with
     * $rankedOnly a guest's unranked plays are left out. Best and average are null without a match.
     *
     * @return array{played: int, best: int|null, average: float|null}
     */
    public function matches(User $user, bool $rankedOnly = false): array
    {
        $finished = $user->plays()->whereNotNull('finished_at')->matches();
        if ($rankedOnly) {
            $finished->where('ranked', true);
        }
        $played = $finished->count();

        return [
            'played' => $played,
            'best' => $played > 0 ? (int) $finished->max('total_score') : null,
            'average' => $played > 0 ? round((float) $finished->avg('total_score'), 1) : null,
        ];
    }

    /**
     * The best finished single play of each game (the rule of `GET /api/single-games/{key}`) next to the game's
     * maximum; best is null without one. With $rankedOnly a guest's unranked plays are left out.
     *
     * @return array<string, array{max: int, best: int|null}> keyed by API round key, play order
     */
    public function singles(User $user, bool $rankedOnly = false): array
    {
        $singles = [];
        foreach (Rounds::all() as $handler) {
            $finished = Play::query()->where('user_id', $user->id)->singles($handler->game())->whereNotNull('finished_at');
            if ($rankedOnly) {
                $finished->where('ranked', true);
            }
            $best = $finished->max('total_score');

            $singles[$handler->key()] = ['max' => $handler->max(), 'best' => $best === null ? null : (int) $best];
        }

        return $singles;
    }

    /**
     * Per game, over the player's finished matches and single plays that include its round: the plays, the answers
     * given in those rounds (a skip is one), the accepted ones and their share in percent (null without an answer).
     *
     * @return array<string, array{played: int, guesses: int, accepted: int, accuracy: float|null}> keyed by API round key, play order
     */
    public function perGame(User $user): array
    {
        $rows = DB::table('plays')
            ->join('round_sets', 'round_sets.id', '=', 'plays.round_set_id')
            ->join('rounds', 'rounds.round_set_id', '=', 'round_sets.id')
            ->leftJoin('play_rounds', fn ($join) => $join
                ->on('play_rounds.play_id', '=', 'plays.id')
                ->on('play_rounds.round_id', '=', 'rounds.id'))
            ->leftJoin('guesses', 'guesses.play_round_id', '=', 'play_rounds.id')
            ->where('plays.user_id', $user->id)
            ->whereNotNull('plays.finished_at')
            ->whereIn('round_sets.kind', [RoundSetKind::Solo->value, RoundSetKind::Single->value])
            ->groupBy('rounds.game')
            ->selectRaw('rounds.game as game, count(distinct plays.id) as played, count(guesses.id) as guesses, coalesce(sum(guesses.accepted), 0) as accepted')
            ->get();

        $stats = [];
        foreach (Rounds::all() as $handler) {
            $row = $rows->first(fn (object $row) => Game::from($row->game) === $handler->game());
            $guesses = (int) ($row->guesses ?? 0);
            $accepted = (int) ($row->accepted ?? 0);

            $stats[$handler->key()] = [
                'played' => (int) ($row->played ?? 0),
                'guesses' => $guesses,
                'accepted' => $accepted,
                'accuracy' => $guesses > 0 ? round($accepted / $guesses * 100, 1) : null,
            ];
        }

        return $stats;
    }

    /**
     * Per game, over the player's finished matches that include its round: the matches, the best and the average score
     * of that round (a round without a play round scores 0; null without a match) and the maximum of a new round.
     * Single plays and battles don't count.
     *
     * @return array<string, array{plays: int, best: int|null, average: float|null, max: int}> keyed by API round key, play order
     */
    public function games(User $user): array
    {
        $rows = DB::table('plays')
            ->join('round_sets', 'round_sets.id', '=', 'plays.round_set_id')
            ->join('rounds', 'rounds.round_set_id', '=', 'round_sets.id')
            ->leftJoin('play_rounds', fn ($join) => $join
                ->on('play_rounds.play_id', '=', 'plays.id')
                ->on('play_rounds.round_id', '=', 'rounds.id'))
            ->where('plays.user_id', $user->id)
            ->whereNotNull('plays.finished_at')
            ->where('round_sets.kind', RoundSetKind::Solo->value)
            ->groupBy('rounds.game')
            ->selectRaw('rounds.game as game, count(distinct plays.id) as plays, max(coalesce(play_rounds.score, 0)) as best, avg(coalesce(play_rounds.score, 0)) as average')
            ->get();

        $games = [];
        foreach (Rounds::all() as $handler) {
            $row = $rows->first(fn (object $row) => Game::from($row->game) === $handler->game());
            $plays = (int) ($row->plays ?? 0);

            $games[$handler->key()] = [
                'plays' => $plays,
                'best' => $plays > 0 ? (int) ($row->best ?? 0) : null,
                'average' => $plays > 0 ? round((float) ($row->average ?? 0), 1) : null,
                'max' => $handler->max(),
            ];
        }

        return $games;
    }

    /**
     * How many of the player's finished matches have their total in each bucket, empty buckets included.
     *
     * @return list<array{from: int, to: int, count: int}>
     */
    public function histogram(User $user): array
    {
        $buckets = self::buckets(self::minTotal(), Rounds::maxTotal());
        $counts = array_fill(0, count($buckets), 0);
        foreach ($user->plays()->whereNotNull('finished_at')->matches()->pluck('total_score') as $total) {
            $counts[self::bucketOf((int) $total, $buckets)]++;
        }

        return array_map(fn (array $bucket, int $count) => [...$bucket, 'count' => $count], $buckets, $counts);
    }

    /**
     * The share, in percent, of the players with a finished match whose best total is below $best; deleted accounts
     * and guests are left out. $best is the caller's best finished match, so a caller with an account is one of the
     * players and never below. Null without a best.
     */
    public function percentile(?int $best): ?int
    {
        if ($best === null) {
            return null;
        }

        $bests = DB::table('plays')
            ->join('round_sets', 'round_sets.id', '=', 'plays.round_set_id')
            ->join('users', 'users.id', '=', 'plays.user_id')
            ->where('round_sets.kind', RoundSetKind::Solo->value)
            ->whereNull('users.deleted_at')
            ->where('users.guest', false)
            ->whereNotNull('plays.finished_at')
            ->groupBy('plays.user_id')
            ->selectRaw('max(plays.total_score) as best');
        $row = DB::query()
            ->fromSub($bests, 'bests')
            ->selectRaw('count(*) as players, coalesce(sum(bests.best < ?), 0) as below', [$best])
            ->first();
        $players = (int) ($row->players ?? 0);

        return $players > 0 ? (int) round(100 * (int) ($row->below ?? 0) / $players) : null;
    }
}
