<?php

namespace Database\Seeders;

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\LexiconSource;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Models\ClubStadium;
use App\Models\Entity;
use App\Models\LexiconWord;
use App\Models\Puzzle;
use App\Puzzles\ConnectionsSchema;
use App\Support\TextNormalizer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports the prototype's content (database/seeders/data/prototype.json, its DATA object verbatim) into the
 * catalogue, the puzzles and the lexicon. Idempotent: a second run changes nothing. Seeded puzzles are found
 * again by (game, source seed, label).
 */
class PrototypeContentSeeder extends Seeder
{
    /** Kinds of the left and right side of each Connections set, in prototype order, with the expected title. */
    private const array CONNECTION_SETS = [
        ['Match the player to his country', EntityKind::Person, EntityKind::Nation],
        ['Match the stadium to its club', EntityKind::Stadium, EntityKind::Club],
    ];

    /** Kind of each Step by Step answer. */
    private const array STEP_ANSWERS = [
        'Zinedine Zidane' => EntityKind::Person,
        'Ajax' => EntityKind::Club,
    ];

    public function __construct(private readonly EntityWriter $writer) {}

    public function run(): void
    {
        $data = json_decode((string) file_get_contents(__DIR__.'/data/prototype.json'), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($data) {
            $this->words($data['words']);
            foreach ($data['spojnice'] as $i => $set) {
                $this->connections($i, $set);
            }
            foreach ($data['kzz'] as $question) {
                $this->quickfire($question);
            }
            foreach ($data['korak'] as $puzzle) {
                $this->stepByStep($puzzle);
            }
            foreach ($data['asoc'] as $puzzle) {
                $this->associations($puzzle);
            }
        });
    }

    /**
     * @param  list<string>  $words
     */
    private function words(array $words): void
    {
        foreach ($words as $word) {
            if (TextNormalizer::lexiconWord($word) !== $word) {
                throw new RuntimeException("Prototype word \"$word\" is not 2 to 12 letters A-Z.");
            }
            LexiconWord::query()->firstOrCreate(['word' => $word], [
                'display' => $word,
                'length' => mb_strlen($word),
                'source' => LexiconSource::Seed,
                'enabled' => true,
            ]);
        }
    }

    /**
     * @param  array{title: string, pairs: list<array{string, string}>}  $set
     */
    private function connections(int $index, array $set): void
    {
        [$title, $leftKind, $rightKind] = self::CONNECTION_SETS[$index]
            ?? throw new RuntimeException("Unexpected Connections set $index.");
        if ($set['title'] !== $title) {
            throw new RuntimeException("Connections set $index is \"{$set['title']}\", expected \"$title\".");
        }

        // The prototype's sets have ten pairs; a round has ConnectionsSchema::PAIRS (#86), so the first ones are kept.
        $pairs = [];
        foreach (array_slice($set['pairs'], 0, ConnectionsSchema::PAIRS) as [$leftText, $rightText]) {
            $right = $this->writer->findOrCreate($rightKind, $rightText);
            $left = $this->writer->findOrCreate($leftKind, $leftText, $leftKind === EntityKind::Person ? ['nation_id' => $right->id] : []);
            if ($leftKind === EntityKind::Stadium) {
                ClubStadium::query()->firstOrCreate(['club_id' => $right->id, 'stadium_id' => $left->id]);
            }
            $pairs[] = ['left' => $this->answer($left, $leftText), 'right' => $this->answer($right, $rightText)];
        }

        $this->puzzle(Game::Connections, $title, ['title' => $title], ['pairs' => $pairs]);
    }

    /**
     * @param  array{q: string, o: list<string>, a: int}  $question
     */
    private function quickfire(array $question): void
    {
        $this->puzzle(Game::Quickfire, $question['q'],
            ['question' => $question['q'], 'options' => $question['o']],
            ['answer_index' => $question['a']]);
    }

    /**
     * @param  array{a: string, al: list<string>, steps: list<string>}  $puzzle
     */
    private function stepByStep(array $puzzle): void
    {
        $kind = self::STEP_ANSWERS[$puzzle['a']] ?? throw new RuntimeException("Unknown kind for Step by Step answer \"{$puzzle['a']}\".");
        $entity = $this->writer->findOrCreate($kind, $puzzle['a'], aliases: $this->aliases($puzzle['a'], $puzzle['al']));

        $this->puzzle(Game::StepByStep, $puzzle['a'],
            ['steps' => $puzzle['steps']],
            ['answer' => $this->answer($entity, $puzzle['a']), 'extra_aliases' => []]);
    }

    /**
     * Each column is [clue, clue, clue, clue, answer, [aliases]]; the answers are people.
     *
     * @param  array{cols: list<array{string, string, string, string, string, list<string>}>, conn: string, keys: list<list<string>>}  $puzzle
     */
    private function associations(array $puzzle): void
    {
        $content = [];
        $solution = [];
        foreach ($puzzle['cols'] as $i => $column) {
            $key = chr(ord('A') + $i);
            $entity = $this->writer->findOrCreate(EntityKind::Person, $column[4], aliases: $this->aliases($column[4], $column[5]));
            $content[] = ['key' => $key, 'clues' => array_slice($column, 0, 4)];
            $solution[] = ['key' => $key, 'answer' => $this->answer($entity, $column[4]), 'extra_aliases' => []];
        }

        $this->puzzle(Game::Associations, $puzzle['conn'],
            ['columns' => $content],
            ['columns' => $solution, 'final' => ['text' => $puzzle['conn'], 'accept' => [], 'keyword_groups' => $puzzle['keys']]]);
    }

    /**
     * The prototype doesn't type its aliases: one made only of words of the name is short (messi, kylian),
     * anything else a nickname (zizou, leo messi).
     *
     * @param  list<string>  $aliases
     * @return list<array{alias: string, type: AliasType}>
     */
    private function aliases(string $name, array $aliases): array
    {
        $nameWords = explode(' ', TextNormalizer::norm($name));

        return array_map(fn (string $alias) => [
            'alias' => $alias,
            'type' => array_diff(explode(' ', TextNormalizer::norm($alias)), $nameWords) === [] ? AliasType::Short : AliasType::Nickname,
        ], $aliases);
    }

    /**
     * @return array{text: string, entity_id: int}
     */
    private function answer(Entity $entity, string $text): array
    {
        return ['text' => $text, 'entity_id' => $entity->id];
    }

    /**
     * Creates the seeded puzzle, or brings an existing one in line; an unchanged one is not touched.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $solution
     */
    private function puzzle(Game $game, string $label, array $content, array $solution): void
    {
        $puzzle = Puzzle::query()->firstOrNew(['game' => $game, 'source' => PuzzleSource::Seed, 'label' => $label]);
        if (! $puzzle->exists) {
            $puzzle->fill(['status' => PuzzleStatus::Published, 'published_at' => now()]);
        }
        if (! $puzzle->exists || ! Puzzle::sameJson($puzzle->content, $content)) {
            $puzzle->content = $content;
        }
        if (! $puzzle->exists || ! Puzzle::sameJson($puzzle->solution, $solution)) {
            $puzzle->solution = $solution;
        }
        if (! $puzzle->exists || $puzzle->isDirty()) {
            $puzzle->save();
        }
    }
}
