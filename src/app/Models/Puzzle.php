<?php

namespace App\Models;

use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Puzzles\PuzzleLockedException;
use App\Puzzles\PuzzleSchemas;
use App\Puzzles\PuzzleValidator;
use App\Scopes\ScopeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Hand-written or generated content for one game. content is what a player sees; solution, context_id (the
 * competition, edition, club or national team the puzzle is about) and category (a Connections puzzle's kind)
 * never serialise. A save that changes content or solution validates them against the game's schema (App\Puzzles);
 * difficulty, context_id and category are validated on every save; puzzle_entities is rebuilt from the solution and
 * the context. Once a round uses the puzzle, content and solution are frozen: an edit is a new puzzle with
 * supersedes_id, and the old one is retired. The context and the category are metadata and may change on a played
 * puzzle.
 *
 * @property int $id
 * @property Game $game
 * @property PuzzleCategory|null $category
 * @property PuzzleStatus $status
 * @property int|null $difficulty
 * @property string|null $label
 * @property array<string, mixed> $content
 * @property array<string, mixed> $solution
 * @property PuzzleSource $source
 * @property CarbonImmutable|null $facts_as_of
 * @property int|null $context_id
 * @property int|null $supersedes_id
 * @property int|null $created_by
 * @property CarbonImmutable|null $published_at
 */
#[Fillable([
    'game', 'category', 'status', 'difficulty', 'label', 'content', 'solution', 'source', 'facts_as_of', 'context_id',
    'supersedes_id', 'created_by', 'published_at',
])]
#[Hidden(['solution', 'context_id', 'context', 'category'])]
class Puzzle extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['status' => 'draft'];

    /**
     * True when two decoded JSON values are equal regardless of object key order (MySQL's JSON type reorders
     * object keys, so a value read back is not === to the one written).
     */
    public static function sameJson(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    /** Rebuilds puzzle_entities from the entity_ids in the solution and the context. */
    public function syncEntities(): void
    {
        $links = [];
        foreach (PuzzleSchemas::for($this->game)->links($this->solution, $this->context_id) as [$entityId, $role]) {
            $links[$entityId.'|'.$role->value] = ['puzzle_id' => $this->id, 'entity_id' => $entityId, 'role' => $role];
        }

        $this->entityLinks()->delete();
        foreach ($links as $link) {
            PuzzleEntity::query()->create($link);
        }
        app(ScopeResolver::class)->resolvePuzzle($this);
    }

    /**
     * @return HasMany<PuzzleEntity, $this>
     */
    public function entityLinks(): HasMany
    {
        return $this->hasMany(PuzzleEntity::class);
    }

    /**
     * The competition, edition, club or national team the puzzle is about. Never serialised.
     *
     * @return BelongsTo<Entity, $this>
     */
    public function context(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'context_id');
    }

    /**
     * @return HasMany<RoundPuzzle, $this>
     */
    public function roundPuzzles(): HasMany
    {
        return $this->hasMany(RoundPuzzle::class);
    }

    /**
     * @return BelongsTo<Puzzle, $this>
     */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected static function booted(): void
    {
        static::saving(function (Puzzle $puzzle) {
            app(PuzzleValidator::class)->validate($puzzle);
        });

        static::updating(function (Puzzle $puzzle) {
            $edited = ! self::sameJson($puzzle->getOriginal('content'), $puzzle->content)
                || ! self::sameJson($puzzle->getOriginal('solution'), $puzzle->solution);
            if ($edited && $puzzle->roundPuzzles()->exists()) {
                throw new PuzzleLockedException($puzzle);
            }
        });

        static::saved(function (Puzzle $puzzle) {
            if ($puzzle->wasRecentlyCreated || $puzzle->wasChanged('solution') || $puzzle->wasChanged('context_id')) {
                $puzzle->syncEntities();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'game' => Game::class,
            'category' => PuzzleCategory::class,
            'status' => PuzzleStatus::class,
            'source' => PuzzleSource::class,
            'difficulty' => 'integer',
            'context_id' => 'integer',
            'content' => 'array',
            'solution' => 'array',
            'facts_as_of' => 'immutable_date',
            'published_at' => 'immutable_datetime',
        ];
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
