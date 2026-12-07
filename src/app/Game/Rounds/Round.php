<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Enums\PuzzleStatus;
use App\Game\NoContentException;
use App\Models\EntityAlias;
use App\Models\Guess;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundPuzzle;
use App\Models\RoundSet;
use App\Models\Scope;
use App\Support\TextNormalizer;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * One of the five games. prepare() picks the content of a new round (stored on rounds and round_puzzles) and the
 * empty state (play_rounds.state); the action methods of each subclass change the state and throw
 * RoundActionException when the rules say no; view() is everything the player may see right now and never an
 * answer before it is revealed.
 *
 * Every handler reads a PlayRound with round.roundPuzzles.puzzle loaded.
 */
abstract class Round
{
    abstract public function game(): Game;

    /** The round's key in the API (GameResource rounds, my games). */
    abstract public function key(): string;

    /**
     * With a scope, the round's puzzles come only from the puzzles that belong to it (puzzle_scopes). With $previous (the
     * round set of the battle a Rematch follows), the round avoids that set's puzzles when enough other ones exist.
     *
     * @return array{payload: array<string, mixed>|null, secret: array<string, mixed>|null, puzzle_ids: list<int>, state: array<string, mixed>}
     */
    abstract public function prepare(?Scope $scope = null, ?RoundSet $previous = null): array;

    /** How many published puzzles one round of this game uses (0: the game has no puzzles). */
    abstract public function puzzlesNeeded(): int;

    /**
     * @return array<string, mixed>
     */
    abstract public function view(PlayRound $round): array;

    abstract public function score(PlayRound $round): int;

    abstract public function max(): int;

    abstract public function isCompleted(PlayRound $round): bool;

    /**
     * The maximum of a stored round. It differs from max(), the maximum of a new one, where a round keeps the size it
     * was made with (a Connections round of ten pairs from before #86).
     */
    public function maxFor(PlayRound $round): int
    {
        return $this->max();
    }

    /**
     * Whether the round leaves nothing more for the player to do, so the play may finish on its own. A completed
     * round is settled unless its handler still takes an action after completion.
     */
    public function isSettled(PlayRound $round): bool
    {
        return $this->isCompleted($round);
    }

    /** The round's seconds of play: config game.<key>.seconds. */
    public function seconds(): int
    {
        return (int) config('game.'.$this->key().'.seconds');
    }

    /**
     * Starts the clock of a round that has none and is not completed (state play_ends_at, epoch ms). Returns true
     * when the state changed. Longest Word starts its own clock at Stop.
     */
    public function begin(PlayRound $round): bool
    {
        if (($round->state['play_ends_at'] ?? null) !== null || $this->isCompleted($round)) {
            return false;
        }
        $this->update($round, ['play_ends_at' => now()->getTimestampMs() + $this->seconds() * 1000]);

        return true;
    }

    /**
     * Time-based changes: the round's clock ran out (plus game.<key>.grace_seconds, none by default), so the round
     * closes as its own give up does (expire()) and is marked timed_out; the score stays. Returns true when the state
     * changed.
     */
    public function tick(PlayRound $round): bool
    {
        $endsAt = $round->state['play_ends_at'] ?? null;
        if ($endsAt === null || $this->isCompleted($round) || now()->getTimestampMs() < $endsAt + $this->graceMs()) {
            return false;
        }
        $this->expire($round);
        $this->update($round, ['timed_out' => true]);

        return true;
    }

    /** The state change that closes the round when its clock runs out; the score stays. */
    protected function expire(PlayRound $round): void {}

    /**
     * The clock keys of a view: scalars only, never an answer.
     *
     * @return array{seconds: int, play_ends_at: int|null, timed_out: bool}
     */
    protected function clock(PlayRound $round): array
    {
        return [
            'seconds' => $this->seconds(),
            'play_ends_at' => $round->state['play_ends_at'] ?? null,
            'timed_out' => (bool) ($round->state['timed_out'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    protected function update(PlayRound $round, array $changes): void
    {
        $round->state = array_replace($round->state ?? [], $changes);
    }

    /** Records one answer the player gave (guesses table). */
    protected function record(PlayRound $round, string $target, string $input, string $inputNorm, bool $accepted, int $points): void
    {
        Guess::query()->create([
            'play_round_id' => $round->id,
            'target' => $target,
            'input' => mb_substr($input, 0, 100),
            'input_norm' => mb_substr($inputNorm, 0, 100),
            'accepted' => $accepted,
            'points' => $points,
        ]);
    }

    /**
     * The round's puzzles in position order.
     *
     * @return list<Puzzle>
     */
    protected function puzzles(PlayRound $round): array
    {
        return $round->round->roundPuzzles->map(fn (RoundPuzzle $rp) => $rp->puzzle)->values()->all();
    }

    protected function puzzle(PlayRound $round): Puzzle
    {
        return $this->puzzles($round)[0];
    }

    /**
     * The published puzzles of this game; with a scope, only puzzles that belong to it. Puzzles in $without are left
     * out.
     *
     * @param  list<int>  $without
     * @return EloquentBuilder<Puzzle>
     */
    protected function eligiblePuzzles(?Scope $scope, array $without = []): EloquentBuilder
    {
        return Puzzle::query()
            ->where('game', $this->game())
            ->where('status', PuzzleStatus::Published)
            ->when($scope, fn ($query, Scope $scope) => $query->whereExists(fn (Builder $q) => $q
                ->from('puzzle_scopes')
                ->whereColumn('puzzle_scopes.puzzle_id', 'puzzles.id')
                ->where('puzzle_scopes.scope_id', $scope->id)))
            ->when($without !== [], fn ($query) => $query->whereNotIn('id', $without));
    }

    /**
     * Ids of $count different eligible puzzles, in random order. Puzzles in $avoid are left out; when that leaves
     * fewer than $count, the pick is made again from all of them, a fresh random pick. $narrow restricts both picks
     * further (Connections: the drawn category).
     *
     * @param  list<int>  $avoid
     * @param  (Closure(EloquentBuilder<Puzzle>): mixed)|null  $narrow
     * @return list<int>
     */
    protected function pickPuzzles(int $count, string $missing, ?Scope $scope = null, array $avoid = [], ?Closure $narrow = null): array
    {
        $pick = function (array $without) use ($count, $scope, $narrow): array {
            $query = $this->eligiblePuzzles($scope, $without);
            if ($narrow !== null) {
                $narrow($query);
            }

            return $query
                ->inRandomOrder()
                ->limit($count)
                ->pluck('id')
                ->all();
        };

        $ids = $pick($avoid);
        if (count($ids) !== $count && $avoid !== []) {
            $ids = $pick([]);
        }

        return count($ids) === $count ? $ids : throw new NoContentException($missing);
    }

    /**
     * The puzzles this game used in $previous (empty without one).
     *
     * @return list<int>
     */
    protected function previousPuzzleIds(?RoundSet $previous): array
    {
        if ($previous === null) {
            return [];
        }

        return RoundPuzzle::query()
            ->whereHas('round', fn ($query) => $query->where('round_set_id', $previous->id)->where('game', $this->game()))
            ->pluck('puzzle_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The normalised spellings that count as this answer: the entity's aliases plus the puzzle's extra ones (or
     * the answer text when it is not an entity).
     *
     * @param  array{text: string, entity_id: int|null}  $answer
     * @param  list<string>  $extra
     * @return list<string>
     */
    protected function accepted(array $answer, array $extra): array
    {
        $aliases = $answer['entity_id'] !== null
            ? EntityAlias::query()->where('entity_id', $answer['entity_id'])->pluck('alias_norm')->all()
            : [TextNormalizer::norm($answer['text'])];

        return array_values(array_unique([...$aliases, ...array_map(TextNormalizer::norm(...), $extra)]));
    }

    protected function points(string $key): mixed
    {
        return config('game.points.'.$key);
    }

    private function graceMs(): int
    {
        return (int) config('game.'.$this->key().'.grace_seconds', 0) * 1000;
    }
}
