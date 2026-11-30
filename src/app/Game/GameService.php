<?php

namespace App\Game;

use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Solo games: a game is a play on its own round set, a five-game match (kind solo) or a single play of one game
 * (kind single). The round set holds the content (rounds, round_puzzles), the play holds the player's progress
 * (play_rounds, guesses) and the total.
 */
class GameService
{
    /** Relations every handler and GameResource read. */
    public const array WITH = ['roundSet', 'playRounds.round.roundPuzzles.puzzle'];

    /**
     * Starts a new match with fresh content for every round. A match still in progress is finished first, with the
     * score it has: a player has at most one match in progress. Single plays are left alone. With a scope, every
     * round's puzzles come from that scope and the round set keeps it (round_sets.scope_id); no player can choose one
     * yet.
     */
    public function start(User $user, ?Scope $scope = null): Play
    {
        return DB::transaction(function () use ($user, $scope) {
            $this->lockUser($user);

            foreach ($this->inProgress($user)->matches()->lockForUpdate()->get() as $current) {
                $this->markFinished($current);
            }

            return $this->create($user, RoundSetKind::Solo, Rounds::all(), $scope);
        });
    }

    /**
     * Starts a new single play of one game. The single play of that game still in progress is finished first,
     * with the score it has; the match and the single plays of the other games are left alone.
     */
    public function startSingle(User $user, Game $game): Play
    {
        return DB::transaction(function () use ($user, $game) {
            $this->lockUser($user);

            foreach ($this->inProgress($user)->singles($game)->lockForUpdate()->get() as $current) {
                $this->markFinished($current);
            }

            return $this->create($user, RoundSetKind::Single, [Rounds::for($game)]);
        });
    }

    /** The match in progress. */
    public function current(User $user): ?Play
    {
        $play = $this->inProgress($user)->matches()->latest('id')->first();

        return $play ? $this->refresh($play) : null;
    }

    /** The single play of one game in progress. */
    public function currentSingle(User $user, Game $game): ?Play
    {
        $play = $this->inProgress($user)->singles($game)->latest('id')->first();

        return $play ? $this->refresh($play) : null;
    }

    /**
     * Applies time-based changes (Longest Word's clock running out) before the game is shown.
     */
    public function refresh(Play $play): Play
    {
        if ($play->isFinished()) {
            return $play->load(self::WITH);
        }

        DB::transaction(function () use ($play) {
            $locked = Play::query()->lockForUpdate()->findOrFail($play->id);
            if ($locked->isFinished()) {
                return;
            }
            $changed = false;
            foreach ($this->rounds($locked) as $round) {
                if (Rounds::for($round->round->game)->tick($round)) {
                    $this->syncRound($round);
                    $changed = true;
                }
            }
            if ($changed) {
                $this->syncPlay($locked);
            }
        });

        return $play->refresh()->load(self::WITH);
    }

    public function finish(Play $play): Play
    {
        DB::transaction(function () use ($play) {
            $locked = Play::query()->lockForUpdate()->findOrFail($play->id);
            if (! $locked->isFinished()) {
                $this->markFinished($locked);
            }
        });

        return $play->refresh()->load(self::WITH);
    }

    /**
     * Runs one player action on one round, under a lock. A refused action (RoundActionException) still keeps
     * what the clock changed before it, then reaches the player as an error.
     *
     * @param  Closure(PlayRound): void  $action
     */
    public function act(Play $play, Game $game, Closure $action): Play
    {
        $refused = null;

        DB::transaction(function () use ($play, $game, $action, &$refused) {
            $locked = Play::query()->lockForUpdate()->findOrFail($play->id);
            if ($locked->isFinished()) {
                throw RoundActionException::conflict('This game is finished. Start a new one.');
            }
            // A game the play does not have is not found (404), the same as an unknown play.
            $round = $this->rounds($locked)->first(fn (PlayRound $r) => $r->round->game === $game)
                ?? throw (new ModelNotFoundException)->setModel(PlayRound::class);
            $round->setRelation('play', $locked);

            Rounds::for($game)->tick($round);
            try {
                $action($round);
            } catch (RoundActionException $e) {
                $refused = $e;
            }

            $this->syncRound($round);
            $this->syncPlay($locked);
        });

        if ($refused) {
            throw $refused;
        }

        return $play->refresh()->load(self::WITH);
    }

    /**
     * A new play on a new round set with one round per handler, at positions 1..n; with a scope, the rounds' puzzles
     * come from it and the round set keeps it.
     *
     * @param  list<Round>  $handlers
     */
    private function create(User $user, RoundSetKind $kind, array $handlers, ?Scope $scope = null): Play
    {
        // Content first: NoContentException leaves nothing behind.
        $prepared = array_map(fn (Round $handler) => [$handler, $handler->prepare($scope)], $handlers);

        $set = RoundSet::query()->create(['kind' => $kind, 'scope_id' => $scope?->id]);
        $play = Play::query()->create([
            'user_id' => $user->id,
            'round_set_id' => $set->id,
            'started_at' => now(),
        ]);
        foreach ($prepared as $i => [$handler, $round]) {
            $row = $set->rounds()->create([
                'game' => $handler->game(),
                'position' => $i + 1,
                'payload' => $round['payload'],
                'secret' => $round['secret'],
            ]);
            foreach ($round['puzzle_ids'] as $p => $puzzleId) {
                $row->roundPuzzles()->create(['puzzle_id' => $puzzleId, 'position' => $p + 1]);
            }
            $play->playRounds()->create([
                'round_id' => $row->id,
                'state' => $round['state'],
                'started_at' => now(),
            ]);
        }

        return $play->load(self::WITH);
    }

    /**
     * Serializes concurrent starts of the same player, and a start with AccountDeleter::delete(), which locks the same
     * row: a start that waited for the delete finds no live account (the soft delete scope) and creates nothing.
     *
     * @throws AuthenticationException
     */
    private function lockUser(User $user): void
    {
        User::query()->whereKey($user->id)->lockForUpdate()->first() ?? throw new AuthenticationException;
    }

    /**
     * The player's unfinished plays of every kind; callers add matches() or singles().
     *
     * @return Builder<Play>
     */
    private function inProgress(User $user): Builder
    {
        return Play::query()->where('user_id', $user->id)->whereNull('finished_at');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, PlayRound>
     */
    private function rounds(Play $play): \Illuminate\Database\Eloquent\Collection
    {
        return $play->playRounds()->with('round.roundPuzzles.puzzle')->lockForUpdate()->get();
    }

    private function syncRound(PlayRound $round): void
    {
        $handler = Rounds::for($round->round->game);
        $round->score = $handler->score($round);
        if ($round->finished_at === null && $handler->isCompleted($round)) {
            $round->finished_at = now()->toImmutable();
        }
        $round->save();
    }

    /**
     * Total from the rounds; the play finishes on its own once every one of its rounds (five in a match, one in a
     * single play) is completed and settled (Longest Word with a word outside the list waits for Full Time).
     */
    private function syncPlay(Play $play): void
    {
        $rounds = $play->playRounds()->with('round')->get();
        $play->total_score = (int) $rounds->sum('score');
        if ($rounds->isNotEmpty() && $rounds->every(
            fn (PlayRound $r) => $r->finished_at !== null && Rounds::for($r->round->game)->isSettled($r),
        )) {
            $play->finished_at = now()->toImmutable();
        }
        $play->save();
    }

    private function markFinished(Play $play): void
    {
        $play->total_score = (int) $play->playRounds()->sum('score');
        $play->finished_at = now()->toImmutable();
        $play->save();
    }
}
