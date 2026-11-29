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
use App\Models\Scope;
use App\Support\TextNormalizer;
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
     * With a scope, the round's puzzles come only from the puzzles that belong to it (puzzle_scopes).
     *
     * @return array{payload: array<string, mixed>|null, secret: array<string, mixed>|null, puzzle_ids: list<int>, state: array<string, mixed>}
     */
    abstract public function prepare(?Scope $scope = null): array;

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
     * Whether the round leaves nothing more for the player to do, so the play may finish on its own. A completed
     * round is settled unless its handler still takes an action after completion.
     */
    public function isSettled(PlayRound $round): bool
    {
        return $this->isCompleted($round);
    }

    /**
     * Time-based changes (Longest Word's clock). Returns true when the state changed.
     */
    public function tick(PlayRound $round): bool
    {
        return false;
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
     * Ids of $count different published puzzles of this game, in random order; with a scope, only puzzles that
     * belong to it.
     *
     * @return list<int>
     */
    protected function pickPuzzles(int $count, string $missing, ?Scope $scope = null): array
    {
        $ids = Puzzle::query()
            ->where('game', $this->game())
            ->where('status', PuzzleStatus::Published)
            ->when($scope, fn ($query, Scope $scope) => $query->whereExists(fn (Builder $q) => $q
                ->from('puzzle_scopes')
                ->whereColumn('puzzle_scopes.puzzle_id', 'puzzles.id')
                ->where('puzzle_scopes.scope_id', $scope->id)))
            ->inRandomOrder()
            ->limit($count)
            ->pluck('id')
            ->all();

        return count($ids) === $count ? $ids : throw new NoContentException($missing);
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
}
