<?php

namespace App\Game;

use App\Enums\DuelEndReason;
use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use App\Models\Duel;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Models\User;
use App\Versus\DuelReferee;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Games: a game is a play on a round set, a five-game match (kind solo), a single play of one game (kind single) or
 * one player's side of a versus battle (kind duel: two plays on one round set). The round set holds the content
 * (rounds, round_puzzles), the play holds the player's progress (play_rounds, guesses) and the total.
 *
 * A play of a duel locks the duel row before the play row, and tells DuelReferee what the action changed.
 */
class GameService
{
    /** Relations every handler and GameResource read. */
    public const array WITH = ['roundSet', 'playRounds.round.roundPuzzles.puzzle'];

    public function __construct(private readonly DuelReferee $referee) {}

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
                $current->markFinished();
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
                $current->markFinished();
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
     * Applies time-based changes (every game's clock running out) before the game is shown.
     */
    public function refresh(Play $play): Play
    {
        $isDuel = $this->isDuel($play);
        // A finished play is read as it is; a duel play only when its battle is over too (nothing is left to apply).
        if ($play->isFinished() && (! $isDuel || ! $this->battleActive($play))) {
            return $play->load(self::WITH);
        }

        DB::transaction(function () use ($play, $isDuel) {
            $duel = $isDuel ? $this->lockDuel($play) : null;
            // A passed finish deadline is applied when the battle is read, so it holds when the queue is down.
            if ($duel !== null && $duel->isActive()) {
                $this->referee->settleDeadline($duel);
            }

            $locked = Play::query()->lockForUpdate()->findOrFail($play->id);
            if ($locked->isFinished()) {
                return;
            }
            $before = $duel?->isActive() ? $this->referee->progress($locked) : null;
            if ($this->tickRounds($this->rounds($locked))) {
                $this->syncPlay($locked);
                if ($duel !== null && $before !== null) {
                    $this->referee->afterPlay($duel, $locked, $before);
                }
            }
        });

        return $play->refresh()->load(self::WITH);
    }

    public function finish(Play $play): Play
    {
        $isDuel = $this->isDuel($play);
        if ($isDuel) {
            $this->settleDuel($play);
        }

        DB::transaction(function () use ($play, $isDuel) {
            $duel = $isDuel ? $this->lockDuel($play) : null;

            $locked = Play::query()->lockForUpdate()->findOrFail($play->id);
            // A retried finish (double tap, lost response, second tab) of a play the player finished themselves is
            // answered with the game, also when that finish declared the battle. A play the declaration finished
            // (forfeit, deadline, abandon), or one still open, is refused once the battle is over.
            if ($duel !== null && ! $duel->isActive() && ! ($locked->isFinished() && $this->finishedByPlayer($locked, $duel))) {
                throw RoundActionException::conflict('This battle is over.');
            }
            if (! $locked->isFinished()) {
                $before = $duel !== null ? $this->referee->progress($locked) : null;
                // A round whose clock ran out counts as closed, with the points it had.
                $this->tickRounds($this->rounds($locked));
                $locked->markFinished();
                if ($duel !== null && $before !== null) {
                    $this->referee->afterPlay($duel, $locked, $before);
                }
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

        $isDuel = $this->isDuel($play);
        if ($isDuel) {
            $this->settleDuel($play);
        }

        DB::transaction(function () use ($play, $game, $action, $isDuel, &$refused) {
            $duel = $isDuel ? $this->lockDuel($play) : null;
            if ($duel !== null && ! $duel->isActive()) {
                throw RoundActionException::conflict('This battle is over.');
            }

            $locked = Play::query()->lockForUpdate()->findOrFail($play->id);
            if ($locked->isFinished()) {
                throw RoundActionException::conflict('This game is finished. Start a new one.');
            }
            $before = $duel !== null ? $this->referee->progress($locked) : null;
            $rounds = $this->rounds($locked);
            // A game the play does not have is not found (404), the same as an unknown play.
            $round = $rounds->first(fn (PlayRound $r) => $r->round->game === $game)
                ?? throw (new ModelNotFoundException)->setModel(PlayRound::class);
            $round->setRelation('play', $locked);

            // Every round whose clock ran out closes, not only the one acted on; the clock starts on this one only.
            $this->tickRounds($rounds);
            $handler = Rounds::for($game);
            $handler->begin($round);
            try {
                $action($round);
            } catch (RoundActionException $e) {
                $refused = $e;
            }

            $this->syncRound($round);
            $this->syncPlay($locked);
            if ($duel !== null && $before !== null) {
                $this->referee->afterPlay($duel, $locked, $before);
            }
        });

        if ($refused) {
            throw $refused;
        }

        return $play->refresh()->load(self::WITH);
    }

    /**
     * A battle's round set: one set of content (one round per game, in play order) and one play per player, both with the
     * same rounds, puzzles, Longest Word letters and orders, and the same start state. Starts nothing else: a match in
     * progress stays in progress. With $after (a Rematch), the puzzles of that battle are avoided where enough others
     * exist. Call inside the transaction that creates the duel.
     */
    public function createDuel(User $first, User $second, ?Duel $after = null): RoundSet
    {
        $prepared = $this->prepareAll(Rounds::all(), null, $after?->roundSet);
        $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
        $rounds = $this->writeRounds($set, $prepared);
        foreach ([$first, $second] as $user) {
            $this->writePlay($user, $set, $rounds, $prepared);
        }

        return $set;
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
        $prepared = $this->prepareAll($handlers, $scope, null);

        $set = RoundSet::query()->create(['kind' => $kind, 'scope_id' => $scope?->id]);
        $rounds = $this->writeRounds($set, $prepared);

        return $this->writePlay($user, $set, $rounds, $prepared)->load(self::WITH);
    }

    /**
     * @param  list<Round>  $handlers
     * @return list<array{0: Round, 1: array{payload: array<string, mixed>|null, secret: array<string, mixed>|null, puzzle_ids: list<int>, state: array<string, mixed>}}>
     */
    private function prepareAll(array $handlers, ?Scope $scope, ?RoundSet $previous): array
    {
        return array_map(fn (Round $handler) => [$handler, $handler->prepare($scope, $previous)], $handlers);
    }

    /**
     * The rounds and round_puzzles of a set, in the order of $prepared.
     *
     * @param  list<array{0: Round, 1: array{payload: array<string, mixed>|null, secret: array<string, mixed>|null, puzzle_ids: list<int>, state: array<string, mixed>}}>  $prepared
     * @return list<\App\Models\Round>
     */
    private function writeRounds(RoundSet $set, array $prepared): array
    {
        $rows = [];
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
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * A play of the user on the set, with one play round per round and its start state.
     *
     * @param  list<\App\Models\Round>  $rows
     * @param  list<array{0: Round, 1: array{payload: array<string, mixed>|null, secret: array<string, mixed>|null, puzzle_ids: list<int>, state: array<string, mixed>}}>  $prepared
     */
    private function writePlay(User $user, RoundSet $set, array $rows, array $prepared): Play
    {
        $play = Play::query()->create([
            'user_id' => $user->id,
            'round_set_id' => $set->id,
            'started_at' => now(),
            // A guest's play is on no leaderboard, and stays off it when the guest signs up.
            'ranked' => ! $user->guest,
        ]);
        foreach ($rows as $i => $row) {
            $play->playRounds()->create([
                'round_id' => $row->id,
                'state' => $prepared[$i][1]['state'],
                'started_at' => now(),
            ]);
        }

        return $play;
    }

    private function isDuel(Play $play): bool
    {
        return $play->loadMissing('roundSet')->roundSet->kind === RoundSetKind::Duel;
    }

    /**
     * Applies the passed deadlines of a duel play's battle (the finish deadline, a reconnect window) before an action or
     * a finish takes the lock, so a queue that is down or late never lets a player score after them. It runs outside
     * the action's transaction: the presence pull is a network call and the declaration must stay when the action is
     * then refused with "This battle is over.".
     */
    private function settleDuel(Play $play): void
    {
        $duel = Duel::query()->where('round_set_id', $play->round_set_id)->first();
        if ($duel !== null && $duel->isActive()) {
            $this->referee->settle($duel);
        }
    }

    /** Whether the player finished this play themselves: the battle completed, or the play was finished before it ended. */
    private function finishedByPlayer(Play $play, Duel $duel): bool
    {
        return $duel->end_reason === DuelEndReason::Completed
            || ($play->finished_at !== null && $duel->finished_at !== null && $play->finished_at->lt($duel->finished_at));
    }

    /** Whether the battle of a duel play is still running, read without a lock. */
    private function battleActive(Play $play): bool
    {
        $duel = Duel::query()->where('round_set_id', $play->round_set_id)->first();

        return $duel !== null && $duel->isActive();
    }

    /** The duel of a duel play, locked: taken before the play row. */
    private function lockDuel(Play $play): ?Duel
    {
        return Duel::query()->where('round_set_id', $play->round_set_id)->lockForUpdate()->first();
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

    /**
     * Ticks every round of a locked play and syncs the ones the clock closed. True when one changed.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, PlayRound>  $rounds
     */
    private function tickRounds(\Illuminate\Database\Eloquent\Collection $rounds): bool
    {
        $changed = false;
        foreach ($rounds as $round) {
            if (Rounds::for($round->round->game)->tick($round)) {
                $this->syncRound($round);
                $changed = true;
            }
        }

        return $changed;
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
}
