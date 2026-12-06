<?php

use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Content\Wikidata\WikidataClient;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\LexiconSource;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleEntityRole;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Enums\ScopeKind;
use App\Game\Rounds\AssociationsRound;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\LexiconWord;
use App\Models\Puzzle;
use App\Models\PuzzleEntity;
use App\Models\Round;
use App\Models\RoundPuzzle;
use App\Models\RoundSet;
use App\Models\Scope;
use Database\Seeders\ContentPackSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Fixtures\ContentPackFixture;

beforeEach(fn () => Sleep::fake());

afterEach(fn () => ContentPackFixture::cleanup());

/**
 * Syncs a copy of the valid fixture pack with $changes applied.
 *
 * @param  array<string, (callable(mixed): mixed)|null>  $changes
 */
function syncFixturePack(array $changes = [], bool $dryRun = false): SyncReport
{
    return app(ContentSync::class)->run(ContentPack::load(ContentPackFixture::make($changes)), $dryRun);
}

// MySQL's JSON type reorders object keys, so stored content and solution are compared with toEqual.

/** The current (newest) seeded puzzle with this key. */
function seededPuzzle(Game $game, string $key): Puzzle
{
    return Puzzle::query()->where('game', $game)->where('source', PuzzleSource::Seed)->where('label', $key)
        ->orderByDesc('id')->firstOrFail();
}

/** Puts the puzzle into a round, which freezes its content and solution. */
function playPuzzle(Puzzle $puzzle): void
{
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => $puzzle->game, 'position' => 1]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $puzzle->id, 'position' => 1]);
}

/**
 * Row counts of every table the sync writes.
 *
 * @return array<string, int>
 */
function contentRowCounts(): array
{
    return collect(['entities', 'entity_aliases', 'people', 'clubs', 'nations', 'competitions', 'puzzles', 'puzzle_entities', 'lexicon_words', 'scopes'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
}

/**
 * Runs $callback and returns the SQL of every insert, update and delete it sent.
 *
 * @return list<string>
 */
function contentWrites(Closure $callback): array
{
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $callback();

    return $writes;
}

/** Answers every Wikidata request with the fixture entities, labelled with their names, all of the right class. */
function fakeWikidata(): void
{
    ContentPackFixture::useScratchCache();
    $names = collect(ContentPack::load(ContentPackFixture::DIR.'/valid')->entities())->pluck('name', 'qid')->all();
    Http::fake(function (Request $request) use ($names) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (str_starts_with($request->url(), 'https://www.wikidata.org/w/api.php')) {
            $entities = [];
            foreach (explode('|', (string) $query['ids']) as $qid) {
                $entities[$qid] = ['id' => $qid, 'lastrevid' => 1, 'labels' => ['en' => ['language' => 'en', 'value' => $names[$qid]]], 'claims' => []];
            }

            return Http::response(['entities' => $entities]);
        }
        preg_match_all('/wd:(Q\d+) wd:Q\d+/', (string) $query['query'], $matches);
        $bindings = collect($matches[1])->unique()
            ->map(fn (string $qid) => ['item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/$qid"]])->values()->all();

        return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);
    });
}

it('creates a missing puzzle, published, with published_at set', function () {
    $this->freezeSecond();
    $report = syncFixturePack();

    $question = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    $connections = seededPuzzle(Game::Connections, 'fixture-player-nation');
    $player = Entity::query()->where('wikidata_qid', 'Q900001')->firstOrFail();
    $nation = Entity::query()->where('wikidata_qid', 'Q800001')->firstOrFail();
    $club = Entity::query()->where('wikidata_qid', 'Q700001')->firstOrFail();

    expect($question->status)->toBe(PuzzleStatus::Published)
        ->and($question->published_at?->equalTo(now()))->toBeTrue()
        ->and($question->content)->toEqual(['question' => 'Which fixture option is right?', 'options' => ['Alpha', 'Beta', 'Gamma', 'Delta']])
        ->and($question->solution)->toBe(['answer_index' => 1])
        ->and($question->difficulty)->toBe(1)
        ->and($question->tags)->toBe(['Q900001', 'Q800001'])
        ->and(tagLinks($question))->toBe([$player->id, $nation->id])
        ->and($question->toArray())->not->toHaveKey('solution')
        ->and($question->toArray())->not->toHaveKey('difficulty')
        ->and($question->toArray())->not->toHaveKey('tags')
        ->and($connections->difficulty)->toBeNull()
        ->and($connections->tags)->toBeNull()
        ->and($connections->content)->toEqual(['title' => 'Match the fixture player to his nation'])
        ->and($connections->solution['pairs'][0])->toEqual(['left' => ['text' => 'Fixture Player 1', 'entity_id' => $player->id], 'right' => ['text' => 'Fixture Nation 1', 'entity_id' => $nation->id]])
        ->and(seededPuzzle(Game::StepByStep, 'fixture-club')->solution)->toEqual(['answer' => ['text' => 'Fixture Club', 'entity_id' => $club->id], 'extra_aliases' => ['fixture fc']])
        ->and(seededPuzzle(Game::StepByStep, 'fixture-club')->content['steps'])->toHaveCount(7)
        ->and(seededPuzzle(Game::Associations, 'fixture-association')->content['columns'][2])->toEqual(['key' => 'C', 'clues' => ['C clue 1', 'C clue 2', 'C clue 3', 'C clue 4']])
        ->and(seededPuzzle(Game::Associations, 'fixture-association')->solution['final'])->toEqual(['text' => 'Fixture players', 'accept' => ['fixture men'], 'keyword_groups' => [['fixture'], ['player', 'men']]])
        ->and($player->kind)->toBe(EntityKind::Person)
        ->and($club->aliases()->pluck('alias')->sort()->values()->all())->toBe(['FC Fixture', 'Fixture Club', 'The Fixtures'])
        ->and(Puzzle::query()->where('status', PuzzleStatus::Published)->count())->toBe(14)
        ->and($report->count('entities', SyncReport::CREATED))->toBe(21)
        ->and($report->count('quickfire', SyncReport::CREATED))->toBe(11)
        ->and($report->count('connections', SyncReport::CREATED))->toBe(1)
        ->and($report->count('step_by_step', SyncReport::CREATED))->toBe(1)
        ->and($report->count('associations', SyncReport::CREATED))->toBe(1)
        ->and($report->count('words', SyncReport::CREATED))->toBe(3);
});

it('reports only unchanged rows and writes nothing on a second run with the same pack', function () {
    syncFixturePack();
    $report = null;

    $writes = contentWrites(function () use (&$report) {
        $report = syncFixturePack();
    });

    expect($writes)->toBe([])
        ->and($report->changed())->toBeFalse()
        ->and($report->lines())->toBe([
            'entities: 21 unchanged',
            'quickfire: 11 unchanged',
            'connections: 1 unchanged',
            'step_by_step: 1 unchanged',
            'associations: 1 unchanged',
            'words: 3 unchanged',
            'scopes: nothing',
        ]);
});

it('stores the category of a pack Connections puzzle, and none on the other games', function () {
    syncFixturePack();

    expect(seededPuzzle(Game::Connections, 'fixture-player-nation')->category)->toBe(PuzzleCategory::PlayerNationalTeam)
        ->and(Puzzle::query()->where('game', '!=', Game::Connections)->whereNotNull('category')->count())->toBe(0);
});

it('updates a changed category of a played puzzle in place and writes nothing when it is equal', function () {
    syncFixturePack();
    $played = seededPuzzle(Game::Connections, 'fixture-player-nation');
    playPuzzle($played);
    $change = ['connections' => fn (array $items) => [[...$items[0], 'category' => 'player_club']]];

    $report = syncFixturePack($change);

    $current = seededPuzzle(Game::Connections, 'fixture-player-nation');
    expect($current->id)->toBe($played->id)
        ->and($current->category)->toBe(PuzzleCategory::PlayerClub)
        ->and($current->status)->toBe(PuzzleStatus::Published)
        ->and(Puzzle::query()->where('game', Game::Connections)->count())->toBe(1)
        ->and($report->count('connections', SyncReport::UPDATED))->toBe(1);

    $again = null;
    $writes = contentWrites(function () use (&$again, $change) {
        $again = syncFixturePack($change);
    });

    expect($writes)->toBe([])
        ->and($again->count('connections', SyncReport::UNCHANGED))->toBe(1);
});

it('gives a stored Connections puzzle without a category its category in place', function () {
    syncFixturePack();
    $puzzle = seededPuzzle(Game::Connections, 'fixture-player-nation');
    DB::table('puzzles')->where('id', $puzzle->id)->update(['category' => null]);

    $report = syncFixturePack();

    expect(seededPuzzle(Game::Connections, 'fixture-player-nation')->id)->toBe($puzzle->id)
        ->and($puzzle->fresh()?->category)->toBe(PuzzleCategory::PlayerNationalTeam)
        ->and($report->count('connections', SyncReport::UPDATED))->toBe(1);
});

it('supersedes a played Connections puzzle of ten pairs from before the change and keeps its pairs', function () {
    syncFixturePack();
    $old = seededPuzzle(Game::Connections, 'fixture-player-nation');
    $pairs = $old->solution['pairs'];
    foreach ([9, 10] as $n) {
        $pairs[] = [
            'left' => ['text' => "Fixture Player $n", 'entity_id' => entityId(sprintf('Q9000%02d', $n))],
            'right' => ['text' => "Fixture Nation $n", 'entity_id' => entityId(sprintf('Q8000%02d', $n))],
        ];
    }
    // Stored as before the change: ten pairs and no category. Saved quietly, today's schema refuses ten.
    $old->fill(['solution' => ['pairs' => $pairs], 'category' => null])->saveQuietly();
    playPuzzle($old);

    $report = syncFixturePack();

    $new = seededPuzzle(Game::Connections, 'fixture-player-nation');
    expect($new->id)->not->toBe($old->id)
        ->and($new->supersedes_id)->toBe($old->id)
        ->and($new->status)->toBe(PuzzleStatus::Published)
        ->and($new->category)->toBe(PuzzleCategory::PlayerNationalTeam)
        ->and($new->solution['pairs'])->toHaveCount(8)
        ->and($old->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($old->fresh()?->solution['pairs'])->toHaveCount(10)
        ->and($old->fresh()?->roundPuzzles()->count())->toBe(1)
        ->and($report->count('connections', SyncReport::SUPERSEDED))->toBe(1);
});

it('publishes the two hand-written Connections puzzles of the live pack with eight pairs and their category', function () {
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);

    app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    $puzzles = Puzzle::query()->where('game', Game::Connections)->where('status', PuzzleStatus::Published)->orderBy('label')->get()
        ->map(fn (Puzzle $p) => [$p->label, $p->category, $p->content['title'], count($p->solution['pairs'])])->all();

    expect($puzzles)->toBe([
        ['player-national-team-1', PuzzleCategory::PlayerNationalTeam, PuzzleCategory::PlayerNationalTeam->title(), 8],
        ['stadium-club-1', PuzzleCategory::ClubStadium, PuzzleCategory::ClubStadium->title(), 8],
    ]);
});

it('updates facts_as_of of a played puzzle in place', function () {
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);

    $report = syncFixturePack(['quickfire' => function (array $items) {
        $items[0]['facts_as_of'] = now()->format('Y-m-d');

        return $items;
    }]);

    $current = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($current->id)->toBe($played->id)
        ->and($current->facts_as_of?->format('Y-m-d'))->toBe(now()->format('Y-m-d'))
        ->and(Puzzle::query()->where('game', Game::Quickfire)->count())->toBe(11)
        ->and($report->count('quickfire', SyncReport::UPDATED))->toBe(1)
        ->and($report->count('quickfire', SyncReport::UNCHANGED))->toBe(10);
});

it('stores the difficulty and tags of an Associations puzzle, with one tag row per entity', function () {
    syncFixturePack();

    $puzzle = seededPuzzle(Game::Associations, 'fixture-association');
    $qids = ['Q900001', 'Q900002', 'Q900003', 'Q900004'];

    expect($puzzle->difficulty)->toBe(2)
        ->and($puzzle->tags)->toBe($qids)
        ->and(tagLinks($puzzle))->toEqualCanonicalizing(array_map(entityId(...), $qids));
});

it('updates the difficulty or tags of a played Associations puzzle in place', function (array $change, int $difficulty, array $tags) {
    syncFixturePack();
    $played = seededPuzzle(Game::Associations, 'fixture-association');
    playPuzzle($played);
    $changes = ['associations' => fn (array $items) => [[...$items[0], ...$change]]];

    $report = syncFixturePack($changes);

    $current = seededPuzzle(Game::Associations, 'fixture-association');
    expect($current->id)->toBe($played->id)
        ->and($current->status)->toBe(PuzzleStatus::Published)
        ->and($current->difficulty)->toBe($difficulty)
        ->and($current->tags)->toBe($tags)
        ->and(tagLinks($current))->toEqualCanonicalizing(array_map(entityId(...), $tags))
        ->and(Puzzle::query()->where('game', Game::Associations)->count())->toBe(1)
        ->and($report->count('associations', SyncReport::UPDATED))->toBe(1)
        ->and(syncFixturePack($changes)->count('associations', SyncReport::UNCHANGED))->toBe(1);
})->with([
    'difficulty' => [['difficulty' => 3], 3, ['Q900001', 'Q900002', 'Q900003', 'Q900004']],
    'tags' => [['tags' => ['Q700001', 'Q900001']], 2, ['Q700001', 'Q900001']],
]);

it('updates the content or solution of an unplayed puzzle in place', function (Closure $change, string $field, mixed $expected) {
    syncFixturePack();
    $before = seededPuzzle(Game::Quickfire, 'fixture-question-one');

    $report = syncFixturePack(['quickfire' => $change]);

    $after = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($after->id)->toBe($before->id)
        ->and($after->status)->toBe(PuzzleStatus::Published)
        ->and($after->{$field})->toEqual($expected)
        ->and(Puzzle::query()->where('game', Game::Quickfire)->count())->toBe(11)
        ->and($report->count('quickfire', SyncReport::UPDATED))->toBe(1);
})->with([
    'content' => [function (array $items) {
        $items[0]['question'] = 'Which fixture option is correct?';

        return $items;
    }, 'content', ['question' => 'Which fixture option is correct?', 'options' => ['Alpha', 'Beta', 'Gamma', 'Delta']]],
    'solution' => [function (array $items) {
        $items[0]['answer'] = 'Gamma';

        return $items;
    }, 'solution', ['answer_index' => 2]],
]);

it('supersedes a played puzzle whose content or solution changed', function (Closure $change, string $field, mixed $expected) {
    $this->freezeSecond();
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);
    $this->travel(1)->minutes();

    $report = syncFixturePack(['quickfire' => $change]);

    $new = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($new->id)->not->toBe($played->id)
        ->and($new->supersedes_id)->toBe($played->id)
        ->and($new->status)->toBe(PuzzleStatus::Published)
        ->and($new->published_at?->equalTo(now()))->toBeTrue()
        ->and($new->{$field})->toEqual($expected)
        ->and($played->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($played->fresh()?->content['question'])->toBe('Which fixture option is right?')
        ->and($report->count('quickfire', SyncReport::SUPERSEDED))->toBe(1);
})->with([
    'content' => [function (array $items) {
        $items[0]['question'] = 'Which fixture option is correct?';

        return $items;
    }, 'content', ['question' => 'Which fixture option is correct?', 'options' => ['Alpha', 'Beta', 'Gamma', 'Delta']]],
    'solution' => [function (array $items) {
        $items[0]['answer'] = 'Gamma';

        return $items;
    }, 'solution', ['answer_index' => 2]],
]);

it('checks whether a round uses the puzzle with a locking read, after locking the puzzle row', function () {
    // A plain SELECT reads the transaction's snapshot and misses a round a game committed after the sync began;
    // a locking read sees it. The puzzle row lock makes a game's round_puzzles insert (its foreign key check
    // takes a shared lock on the puzzle row) wait until the sync commits.
    syncFixturePack();
    $selects = [];
    DB::listen(function ($query) use (&$selects) {
        if (preg_match('/^\s*select/i', $query->sql) === 1) {
            $selects[] = $query->sql;
        }
    });

    syncFixturePack(['quickfire' => function (array $items) {
        $items[0]['question'] = 'Which fixture option is correct?';

        return $items;
    }]);

    $puzzleLock = array_key_first(array_filter($selects, fn (string $sql) => preg_match('/from `puzzles`.* for update$/', $sql) === 1));
    $playedCheck = array_key_first(array_filter($selects, fn (string $sql) => str_contains($sql, '`round_puzzles`')));
    expect($playedCheck)->not->toBeNull()
        ->and($selects[$playedCheck])->toEndWith('lock in share mode')
        ->and($puzzleLock)->not->toBeNull()
        ->and($puzzleLock)->toBeLessThan($playedCheck);
});

it('supersedes instead of failing when a game uses the puzzle between the played check and the update', function () {
    syncFixturePack();
    $target = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    // A game puts the puzzle into a round right before the sync's update is written: Puzzle::updating then
    // throws PuzzleLockedException.
    Puzzle::saving(function (Puzzle $puzzle) use ($target) {
        if ($puzzle->id === $target->id && ! $puzzle->roundPuzzles()->exists()) {
            playPuzzle($puzzle);
        }
    });

    $report = syncFixturePack(['quickfire' => function (array $items) {
        $items[0]['question'] = 'Which fixture option is correct?';

        return $items;
    }]);

    $new = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($new->id)->not->toBe($target->id)
        ->and($new->supersedes_id)->toBe($target->id)
        ->and($new->status)->toBe(PuzzleStatus::Published)
        ->and($new->content['question'])->toBe('Which fixture option is correct?')
        ->and($target->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($target->fresh()?->content['question'])->toBe('Which fixture option is right?')
        ->and($target->fresh()?->roundPuzzles()->count())->toBe(1)
        ->and($report->count('quickfire', SyncReport::SUPERSEDED))->toBe(1)
        ->and($report->count('quickfire', SyncReport::UPDATED))->toBe(0);
});

it('retires a puzzle whose key is removed from the pack and keeps its row', function () {
    syncFixturePack();
    $removed = seededPuzzle(Game::Quickfire, 'fixture-question-two');

    $report = syncFixturePack(['quickfire' => fn (array $items) => [$items[0], ...array_slice($items, 2)]]);

    expect($removed->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and(seededPuzzle(Game::Quickfire, 'fixture-question-one')->status)->toBe(PuzzleStatus::Published)
        ->and($report->count('quickfire', SyncReport::RETIRED))->toBe(1);
});

it('retires the 16 prototype puzzles on a database seeded with them, and leaves other sources alone', function () {
    seedContent();
    $prototype = Puzzle::query()->pluck('id')->all();
    $authored = Puzzle::query()->create([
        'game' => Game::Quickfire, 'source' => PuzzleSource::Authored, 'status' => PuzzleStatus::Published, 'label' => 'hand-written',
        'content' => ['question' => 'Hand written?', 'options' => ['Yes', 'No', 'Maybe', 'Never']], 'solution' => ['answer_index' => 0],
        'difficulty' => 3, 'tags' => ['Q700001'],
    ]);

    syncFixturePack();

    expect($prototype)->toHaveCount(16)
        ->and(Puzzle::query()->whereIn('id', $prototype)->where('status', PuzzleStatus::Retired)->count())->toBe(16)
        ->and($authored->fresh()?->status)->toBe(PuzzleStatus::Published)
        ->and($authored->fresh()?->only(['difficulty', 'tags']))->toBe(['difficulty' => 3, 'tags' => ['Q700001']])
        ->and(Puzzle::query()->where('status', PuzzleStatus::Published)->where('source', PuzzleSource::Seed)->count())->toBe(14);
});

it('matches a puzzle label to its pack key case-sensitively', function () {
    // The prototype's Step by Step puzzle is labelled "Ajax"; MySQL's collation would match it to the key "ajax".
    seedContent();
    $prototype = seededPuzzle(Game::StepByStep, 'Ajax');

    $report = syncFixturePack(['step_by_step' => function (array $puzzles) {
        $puzzles[0]['key'] = 'ajax';

        return $puzzles;
    }]);

    $new = Puzzle::query()->where('game', Game::StepByStep)->where('source', PuzzleSource::Seed)
        ->get()->firstWhere('label', 'ajax');
    expect($prototype->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($prototype->fresh()?->label)->toBe('Ajax')
        ->and($prototype->fresh()?->content)->toEqual($prototype->content)
        ->and($new)->not->toBeNull()
        ->and($new?->id)->not->toBe($prototype->id)
        ->and($new?->supersedes_id)->toBeNull()
        ->and($new?->status)->toBe(PuzzleStatus::Published)
        ->and($report->count('step_by_step', SyncReport::CREATED))->toBe(1)
        ->and($report->count('step_by_step', SyncReport::RETIRED))->toBe(2)
        ->and($report->count('step_by_step', SyncReport::UPDATED))->toBe(0)
        ->and($report->count('step_by_step', SyncReport::SUPERSEDED))->toBe(0);

    // A second run keeps both apart: the new one is unchanged, the old one stays retired.
    $again = syncFixturePack(['step_by_step' => function (array $puzzles) {
        $puzzles[0]['key'] = 'ajax';

        return $puzzles;
    }]);
    expect($again->lines())->toContain('step_by_step: 1 unchanged');
});

it('creates new words with source seed, disables removed ones and keeps their rows', function () {
    syncFixturePack();
    LexiconWord::query()->create(['word' => 'TERMS', 'display' => 'Terms', 'length' => 5, 'source' => LexiconSource::Term]);

    $report = syncFixturePack(['words' => fn (array $words) => ['FIXTURES', 'NET', 'STRIKER']]);

    expect(LexiconWord::query()->where('word', 'STRIKER')->first()?->only(['display', 'length', 'source', 'enabled']))
        ->toBe(['display' => 'STRIKER', 'length' => 7, 'source' => LexiconSource::Seed, 'enabled' => true])
        ->and(LexiconWord::query()->where('word', 'GOALPOST')->first()?->enabled)->toBeFalse()
        ->and(LexiconWord::query()->where('word', 'TERMS')->first()?->enabled)->toBeTrue()
        ->and($report->count('words', SyncReport::CREATED))->toBe(1)
        ->and($report->count('words', SyncReport::DISABLED))->toBe(1)
        ->and($report->count('words', SyncReport::UNCHANGED))->toBe(2);

    $report = syncFixturePack();

    expect(LexiconWord::query()->where('word', 'GOALPOST')->first()?->enabled)->toBeTrue()
        ->and($report->count('words', SyncReport::ENABLED))->toBe(1)
        ->and($report->count('words', SyncReport::DISABLED))->toBe(1);
});

it('takes a disabled word of another source over as a seed word when the pack enables it, so the pack can disable it again', function () {
    LexiconWord::query()->create(['word' => 'STRIKER', 'display' => 'Striker', 'length' => 7, 'source' => LexiconSource::Suggestion, 'enabled' => false]);

    $report = syncFixturePack(['words' => fn (array $words) => [...$words, 'STRIKER']]);

    expect(LexiconWord::query()->where('word', 'STRIKER')->first()?->only(['display', 'source', 'enabled']))
        ->toBe(['display' => 'Striker', 'source' => LexiconSource::Seed, 'enabled' => true])
        ->and($report->count('words', SyncReport::ENABLED))->toBe(1);

    $report = syncFixturePack();

    expect(LexiconWord::query()->where('word', 'STRIKER')->first()?->enabled)->toBeFalse()
        ->and($report->count('words', SyncReport::DISABLED))->toBe(1);
});

it('leaves an enabled word of another source alone when the pack lists it and when it leaves the pack', function () {
    LexiconWord::query()->create(['word' => 'STRIKER', 'display' => 'Striker', 'length' => 7, 'source' => LexiconSource::Term]);

    syncFixturePack(['words' => fn (array $words) => [...$words, 'STRIKER']]);
    syncFixturePack();

    expect(LexiconWord::query()->where('word', 'STRIKER')->first()?->only(['source', 'enabled']))
        ->toBe(['source' => LexiconSource::Term, 'enabled' => true]);
});

it('leaves no partial writes when the sync fails in the middle', function () {
    // Entities, Quickfire, Connections and Step by Step are written before Associations fails.
    Puzzle::saving(function (Puzzle $puzzle) {
        if ($puzzle->game === Game::Associations) {
            throw new RuntimeException('Associations failed');
        }
    });
    $before = contentRowCounts();

    expect(fn () => syncFixturePack())->toThrow(RuntimeException::class, 'Associations failed')
        ->and(contentRowCounts())->toBe($before)
        ->and($before['entities'])->toBe(0);
});

/**
 * Runs $callback outside the test's RefreshDatabase transaction, as content:sync and db:seed run: a transaction
 * retries only at the outermost level (MySQL rolls back the whole transaction on a deadlock). What it commits is
 * deleted afterwards and the test transaction is begun again.
 */
function outsideTestTransaction(Closure $callback): mixed
{
    DB::rollBack(0);
    try {
        return $callback();
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['puzzle_scopes', 'scope_entities', 'scopes', 'puzzle_entities', 'puzzles', 'entity_aliases', 'people', 'clubs', 'nations', 'stadiums', 'competitions', 'entities', 'lexicon_words'] as $table) {
            DB::table($table)->delete();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        DB::beginTransaction();
    }
}

/**
 * Makes the first $times puzzle saves fail as MySQL fails a deadlock victim; returns a counter of the saves it
 * failed.
 *
 * @return Closure(): int
 */
function deadlockPuzzleSaves(int $times): Closure
{
    $failed = 0;
    Puzzle::saving(function () use (&$failed, $times) {
        if ($failed < $times) {
            $failed++;

            throw new QueryException('mysql', 'insert into `puzzles` ...', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    return function () use (&$failed): int {
        return $failed;
    };
}

it('retries the whole sync after a deadlock and commits the second attempt', function () {
    $failed = deadlockPuzzleSaves(1);

    [$report, $counts, $published] = outsideTestTransaction(fn () => [
        syncFixturePack(),
        contentRowCounts(),
        Puzzle::query()->where('status', PuzzleStatus::Published)->count(),
    ]);

    expect($failed())->toBe(1)
        ->and($published)->toBe(14)
        ->and($counts['entities'])->toBe(21)
        ->and($counts['lexicon_words'])->toBe(3)
        ->and($report->lines())->toBe([
            'entities: 21 created',
            'quickfire: 11 created',
            'connections: 1 created',
            'step_by_step: 1 created',
            'associations: 1 created',
            'words: 3 created',
            'scopes: nothing',
        ]);
});

it('retries a dry run after a deadlock and still writes nothing', function () {
    $failed = deadlockPuzzleSaves(1);

    [$report, $counts] = outsideTestTransaction(fn () => [syncFixturePack(dryRun: true), contentRowCounts()]);

    expect($failed())->toBe(1)
        ->and(array_sum($counts))->toBe(0)
        ->and($report->count('entities', SyncReport::CREATED))->toBe(21)
        ->and($report->count('quickfire', SyncReport::CREATED))->toBe(11)
        ->and($report->count('words', SyncReport::CREATED))->toBe(3);
});

it('gives up after 3 deadlocked attempts and writes nothing', function () {
    $failed = deadlockPuzzleSaves(5);

    [$thrown, $counts] = outsideTestTransaction(function () {
        try {
            syncFixturePack();
        } catch (Throwable $e) {
            return [$e, contentRowCounts()];
        }

        return [null, contentRowCounts()];
    });

    expect($thrown)->toBeInstanceOf(QueryException::class)
        ->and($thrown?->getMessage())->toContain('Deadlock found')
        ->and($failed())->toBe(3)
        ->and(array_sum($counts))->toBe(0);
});

it('does not retry an error that is not a deadlock', function () {
    $saves = 0;
    Puzzle::saving(function () use (&$saves) {
        $saves++;

        throw new RuntimeException('Puzzle failed');
    });

    [$thrown, $counts] = outsideTestTransaction(function () {
        try {
            syncFixturePack();
        } catch (RuntimeException $e) {
            return [$e, contentRowCounts()];
        }

        return [null, contentRowCounts()];
    });

    expect($thrown?->getMessage())->toBe('Puzzle failed')
        ->and($saves)->toBe(1)
        ->and(array_sum($counts))->toBe(0);
});

it('refuses to sync a pack with errors', function () {
    $pack = ContentPack::load(ContentPackFixture::DIR.'/broken');

    expect(fn () => app(ContentSync::class)->run($pack))->toThrow(InvalidArgumentException::class)
        ->and(Puzzle::query()->count())->toBe(0);
});

it('content:sync --dry-run writes nothing and prints the report', function () {
    $dir = ContentPackFixture::make();
    $before = contentRowCounts();

    $this->artisan('content:sync', ['--dry-run' => true, '--path' => $dir])
        ->expectsOutputToContain('Dry run')
        ->expectsOutputToContain('quickfire: 11 created')
        ->expectsOutputToContain('entities: 21 created')
        ->assertSuccessful();

    expect(contentRowCounts())->toBe($before);
});

it('content:sync writes the pack and prints the report', function () {
    $this->artisan('content:sync', ['--path' => ContentPackFixture::make()])
        ->expectsOutputToContain('words: 3 created')
        ->assertSuccessful();

    expect(Puzzle::query()->where('status', PuzzleStatus::Published)->count())->toBe(14);
});

it('content:sync does not read drafts/', function () {
    $draft = json_encode([['key' => 'draft-only-question', 'question' => 'Draft?', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 'A', 'difficulty' => 1, 'tags' => ['Q900001'], 'sources' => []]]);
    $dir = ContentPackFixture::make(extra: ['drafts/quickfire.json' => (string) $draft, 'drafts/broken.json' => '{"not": valid json']);

    $this->artisan('content:sync', ['--path' => $dir])->assertSuccessful();

    expect(Puzzle::query()->where('label', 'draft-only-question')->exists())->toBeFalse()
        ->and(Puzzle::query()->where('source', PuzzleSource::Seed)->count())->toBe(14);
});

it('content:sync prints every error of a broken pack, writes nothing and exits non-zero', function () {
    $this->artisan('content:sync', ['--path' => ContentPackFixture::DIR.'/broken'])
        ->expectsOutputToContain('quickfire.json: duplicate key "fixture-question-one"')
        ->expectsOutputToContain('connections.json: "fixture-player-nation" uses unknown qid "Q123456789"')
        ->expectsOutputToContain('words.json: "Hat-trick" is not 2 to 12 letters A to Z')
        ->assertFailed();

    expect(contentRowCounts()['entities'])->toBe(0);
});

it('content:sync prints warnings and still syncs', function () {
    $dir = ContentPackFixture::make(['quickfire' => function (array $items) {
        $items[0]['facts_as_of'] = '2020-01-01';

        return $items;
    }]);

    $this->artisan('content:sync', ['--path' => $dir])
        ->expectsOutputToContain('facts_as_of 2020-01-01 is older than')
        ->assertSuccessful();

    expect(seededPuzzle(Game::Quickfire, 'fixture-question-one')->facts_as_of?->format('Y-m-d'))->toBe('2020-01-01');
});

it('reports a QID stored with another kind as a pack error: content:sync, --dry-run and the seeder print it and exit non-zero', function () {
    syncFixturePack();
    // Q700001 (Fixture Club) is stored as a club; the pack now calls it a nation.
    $dir = ContentPackFixture::make(['entities' => function (array $entities) {
        $entities[20]['kind'] = 'nation';

        return $entities;
    }]);
    $error = 'entities.json: "Q700001" (Fixture Club) is a club in the database, not a nation (a synced entity keeps its kind)';
    $before = contentRowCounts();
    $checked = ContentPack::load($dir);
    $checked->checkDatabase();

    expect(ContentPack::load($dir)->errors())->toBe([])
        ->and($checked->errors())->toBe([$error])
        ->and(fn () => app(ContentSync::class)->run(ContentPack::load($dir)))->toThrow(InvalidArgumentException::class, $error);

    $this->artisan('content:sync', ['--dry-run' => true, '--path' => $dir])->expectsOutputToContain($error)->assertFailed();
    $this->artisan('content:sync', ['--path' => $dir])->expectsOutputToContain($error)->assertFailed();
    config(['content.path' => $dir]);
    $this->artisan('db:seed', ['--class' => ContentPackSeeder::class, '--force' => true])->expectsOutputToContain($error)->assertFailed();
    $this->artisan('db:seed', ['--force' => true])->expectsOutputToContain($error)->assertFailed();

    expect(contentRowCounts())->toBe($before)
        ->and(Entity::query()->where('wikidata_qid', 'Q700001')->first()?->kind)->toBe(EntityKind::Club);
});

it('content:sync sends no HTTP request without --check-qids', function () {
    Http::fake();
    config(['content.contact_email' => 'content@example.org']);

    $this->artisan('content:sync', ['--path' => ContentPackFixture::make()])->assertSuccessful();

    Http::assertNothingSent();
});

it('content:sync --check-qids runs with the repo URL as the User-Agent contact when the contact email is empty', function () {
    config(['content.contact_email' => '']);
    fakeWikidata();

    $this->artisan('content:sync', ['--check-qids' => true, '--path' => ContentPackFixture::make()])->assertSuccessful();

    $recorded = Http::recorded();
    expect($recorded)->not->toBeEmpty()
        ->and(contentRowCounts()['entities'])->toBeGreaterThan(0);
    foreach ($recorded as [$request]) {
        expect($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0 (https://github.com/abekarovski/footy-knowledge)']);
    }
});

it('content:sync --check-qids sends the contact email in the User-Agent of every Wikidata request when it is set', function () {
    config(['content.contact_email' => 'content@example.org']);
    fakeWikidata();

    $this->artisan('content:sync', ['--check-qids' => true, '--path' => ContentPackFixture::make()])->assertSuccessful();

    $recorded = Http::recorded();
    expect($recorded)->not->toBeEmpty()
        ->and($recorded->filter(fn (array $pair) => str_contains($pair[0]->url(), 'query.wikidata.org/sparql')))->not->toBeEmpty();
    foreach ($recorded as [$request]) {
        expect($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0 (content@example.org)']);
    }
});

it('content:sync --check-qids prints one line, writes nothing and fails when Wikidata fails after the retries', function (Closure $fake, string $message) {
    ContentPackFixture::useScratchCache();
    Http::fake($fake());
    $dir = ContentPackFixture::make();
    $before = contentRowCounts();

    $exit = Artisan::call('content:sync', ['--check-qids' => true, '--path' => $dir]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toBe("Wikidata check failed; nothing was written: {$message}\n")
        ->and(contentRowCounts())->toBe($before);
})->with([
    'HTTP 500' => [
        fn () => fn () => Http::response('Internal Server Error', 500),
        'HTTP request returned status code 500: Internal Server Error',
    ],
    'failed connection' => [
        fn () => Http::failedConnection('cURL error 7: Failed to connect to www.wikidata.org port 443'),
        'Wikidata request failed after 5 attempts: cURL error 7: Failed to connect to www.wikidata.org port 443',
    ],
    'wbgetentities error' => [
        fn () => fn () => Http::response(['error' => ['code' => 'internal_api_error_DBConnectionError', 'info' => 'Cannot access the database']]),
        'Wikidata wbgetentities error: {"code":"internal_api_error_DBConnectionError","info":"Cannot access the database"}',
    ],
]);

it('content:sync --check-qids lets an error that is not a Wikidata failure through with its stack trace, writing nothing', function () {
    Http::fake();
    // A bug in checkQids() or anything below it, not an answer of Wikidata.
    app()->instance(WikidataClient::class, new class extends WikidataClient
    {
        public function entities(array $qids, string $languages = self::DEFAULT_LANGUAGES): array
        {
            throw new RuntimeException('A bug, not a Wikidata failure');
        }
    });
    $dir = ContentPackFixture::make();
    $before = contentRowCounts();

    expect(fn () => Artisan::call('content:sync', ['--check-qids' => true, '--path' => $dir]))
        ->toThrow(RuntimeException::class, 'A bug, not a Wikidata failure')
        ->and(contentRowCounts())->toBe($before);
    Http::assertNothingSent();
});

it('ContentPackSeeder syncs the configured pack and DatabaseSeeder runs it instead of the prototype seeder', function () {
    config(['content.path' => ContentPackFixture::make()]);

    $this->seed(ContentPackSeeder::class);
    expect(Puzzle::query()->where('status', PuzzleStatus::Published)->count())->toBe(14);

    $this->seed();
    expect(Puzzle::query()->count())->toBe(14)
        ->and(EntityAlias::query()->where('alias', 'Zinedine Zidane')->exists())->toBeFalse();
});

/**
 * Changes to the valid fixture pack: two competitions (Fixture Cup Q600001, a cup; Fixture League Q600002, a
 * league), a context on the first puzzle of every game (Step by Step's is its own answer, Fixture Club) and
 * $scopes as scopes.json.
 *
 * @param  list<array<string, mixed>>  $scopes
 * @param  array<string, string>  $types  competition type by QID, instead of cup and league
 * @return array<string, callable(mixed): mixed>
 */
function withContexts(array $scopes = [], array $types = []): array
{
    $first = fn (string $context) => fn (array $items) => [[...$items[0], 'context' => $context], ...array_slice($items, 1)];

    return [
        'entities' => fn (array $entities) => [
            ...$entities,
            ['qid' => 'Q600001', 'kind' => 'competition', 'type' => $types['Q600001'] ?? 'cup', 'name' => 'Fixture Cup', 'aliases' => []],
            ['qid' => 'Q600002', 'kind' => 'competition', 'type' => $types['Q600002'] ?? 'league', 'name' => 'Fixture League', 'aliases' => []],
        ],
        'quickfire' => $first('Q600001'),
        'connections' => $first('Q600002'),
        'step_by_step' => $first('Q700001'),
        'associations' => $first('Q600001'),
        'scopes' => fn () => $scopes,
    ];
}

/** The id of the entity with this QID. */
function entityId(string $qid): int
{
    return Entity::query()->where('wikidata_qid', $qid)->valueOrFail('id');
}

/**
 * The entity ids of the puzzle's context rows in puzzle_entities.
 *
 * @return list<int>
 */
function contextLinks(Puzzle $puzzle): array
{
    return PuzzleEntity::query()->where('puzzle_id', $puzzle->id)->where('role', PuzzleEntityRole::Context)
        ->pluck('entity_id')->all();
}

/**
 * The entity ids of the puzzle's tag rows in puzzle_entities, in id order.
 *
 * @return list<int>
 */
function tagLinks(Puzzle $puzzle): array
{
    return PuzzleEntity::query()->where('puzzle_id', $puzzle->id)->where('role', PuzzleEntityRole::Tag)
        ->orderBy('entity_id')->pluck('entity_id')->all();
}

/** The fixture scopes: one of each kind. */
const FIXTURE_SCOPES = [
    ['slug' => 'fixture-cup', 'name' => 'Fixture Cup', 'kind' => 'competition', 'entity' => 'Q600001'],
    ['slug' => 'fixture-nation', 'name' => 'Fixture Nation', 'kind' => 'nation', 'entity' => 'Q800001'],
    ['slug' => 'fixture-club', 'name' => 'Fixture Club', 'kind' => 'club', 'entity' => 'Q700001'],
    ['slug' => 'fixture-league-90s', 'name' => 'Fixture League in the 90s', 'kind' => 'era', 'entity' => 'Q600002', 'from_year' => 1990, 'to_year' => 1999],
];

it('stores the context of every pack puzzle that names one as context_id with exactly one context row, and none on the others', function () {
    syncFixturePack(withContexts());
    $cup = entityId('Q600001');
    $club = entityId('Q700001');
    $stepByStep = seededPuzzle(Game::StepByStep, 'fixture-club');

    expect(seededPuzzle(Game::Quickfire, 'fixture-question-one')->context_id)->toBe($cup)
        ->and(contextLinks(seededPuzzle(Game::Quickfire, 'fixture-question-one')))->toBe([$cup])
        ->and(contextLinks(seededPuzzle(Game::Connections, 'fixture-player-nation')))->toBe([entityId('Q600002')])
        ->and(contextLinks($stepByStep))->toBe([$club])
        ->and(PuzzleEntity::query()->where('puzzle_id', $stepByStep->id)->where('role', PuzzleEntityRole::Answer)->pluck('entity_id')->all())->toBe([$club])
        ->and(contextLinks(seededPuzzle(Game::Associations, 'fixture-association')))->toBe([$cup])
        ->and(seededPuzzle(Game::Quickfire, 'fixture-question-two')->context_id)->toBeNull()
        ->and(contextLinks(seededPuzzle(Game::Quickfire, 'fixture-question-two')))->toBe([])
        ->and(PuzzleEntity::query()->where('role', PuzzleEntityRole::Context)->count())->toBe(4)
        ->and(seededPuzzle(Game::Quickfire, 'fixture-question-one')->toArray())->not->toHaveKey('context_id');
});

it('gives a played puzzle a context in place and takes it away again: same row, its round still reads it', function () {
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);

    $this->artisan('content:sync', ['--path' => ContentPackFixture::make(withContexts())])
        ->expectsOutputToContain('quickfire: 1 updated, 10 unchanged')
        ->assertSuccessful();

    $current = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    $round = RoundPuzzle::query()->where('puzzle_id', $played->id)->firstOrFail();
    expect($current->id)->toBe($played->id)
        ->and($current->status)->toBe(PuzzleStatus::Published)
        ->and($current->supersedes_id)->toBeNull()
        ->and($current->context_id)->toBe(entityId('Q600001'))
        ->and(contextLinks($current))->toBe([entityId('Q600001')])
        ->and($round->puzzle?->id)->toBe($played->id)
        ->and($round->puzzle?->content)->toEqual($played->content)
        ->and(Puzzle::query()->where('game', Game::Quickfire)->count())->toBe(11);

    $report = syncFixturePack();

    expect(seededPuzzle(Game::Quickfire, 'fixture-question-one')->id)->toBe($played->id)
        ->and($played->fresh()?->context_id)->toBeNull()
        ->and(contextLinks($played))->toBe([])
        ->and($report->count('quickfire', SyncReport::UPDATED))->toBe(1)
        ->and($report->count('quickfire', SyncReport::SUPERSEDED))->toBe(0);
});

it('supersedes a played puzzle whose content changed together with its context, and the new row has the context', function () {
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);
    $changes = withContexts();
    $context = $changes['quickfire'];
    $changes['quickfire'] = function (array $items) use ($context) {
        $items[0]['question'] = 'Which fixture option is correct?';

        return $context($items);
    };

    $report = syncFixturePack($changes);

    $new = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($new->id)->not->toBe($played->id)
        ->and($new->supersedes_id)->toBe($played->id)
        ->and($new->context_id)->toBe(entityId('Q600001'))
        ->and(contextLinks($new))->toBe([entityId('Q600001')])
        ->and($played->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($played->fresh()?->context_id)->toBeNull()
        ->and($report->count('quickfire', SyncReport::SUPERSEDED))->toBe(1);
});

it('content:sync --dry-run writes no competition, context or scope', function () {
    syncFixturePack();
    $before = contentRowCounts();

    $this->artisan('content:sync', ['--dry-run' => true, '--path' => ContentPackFixture::make(withContexts(FIXTURE_SCOPES))])
        ->expectsOutputToContain('Dry run')
        ->expectsOutputToContain('entities: 2 created, 21 unchanged')
        ->expectsOutputToContain('quickfire: 1 updated, 10 unchanged')
        ->expectsOutputToContain('scopes: 4 created')
        ->assertSuccessful();

    expect(contentRowCounts())->toBe($before)
        ->and(Puzzle::query()->whereNotNull('context_id')->count())->toBe(0);
});

it('creates a competition with its type, updates a changed type and leaves an equal one alone', function () {
    $report = syncFixturePack(withContexts());

    $cup = Entity::query()->where('wikidata_qid', 'Q600001')->firstOrFail();
    expect($cup->kind)->toBe(EntityKind::Competition)
        ->and($cup->competition?->type)->toBe(CompetitionType::Cup)
        ->and(Entity::query()->where('wikidata_qid', 'Q600002')->firstOrFail()->competition?->type)->toBe(CompetitionType::League)
        ->and($report->count('entities', SyncReport::CREATED))->toBe(23);

    $report = syncFixturePack(withContexts(types: ['Q600001' => 'continental']));

    expect($cup->fresh()?->competition?->type)->toBe(CompetitionType::Continental)
        ->and($report->count('entities', SyncReport::UPDATED))->toBe(1)
        ->and($report->count('entities', SyncReport::UNCHANGED))->toBe(22);
});

it('writes nothing on a second run of a pack with competitions, contexts and scopes', function () {
    syncFixturePack(withContexts(FIXTURE_SCOPES));
    $report = null;

    $writes = contentWrites(function () use (&$report) {
        $report = syncFixturePack(withContexts(FIXTURE_SCOPES));
    });

    expect($writes)->toBe([])
        ->and($report->lines())->toBe([
            'entities: 23 unchanged',
            'quickfire: 11 unchanged',
            'connections: 1 unchanged',
            'step_by_step: 1 unchanged',
            'associations: 1 unchanged',
            'words: 3 unchanged',
            'scopes: 4 unchanged',
        ]);
});

it('creates the scopes of scopes.json, updates a changed one by slug and keeps one that left the pack', function () {
    $report = syncFixturePack(withContexts(FIXTURE_SCOPES));

    $scopes = Scope::query()->orderBy('slug')->get()->keyBy('slug');
    expect($report->count('scopes', SyncReport::CREATED))->toBe(4)
        ->and($scopes->keys()->all())->toBe(['fixture-club', 'fixture-cup', 'fixture-league-90s', 'fixture-nation'])
        ->and($scopes['fixture-cup']->only(['name', 'kind', 'entity_id', 'from_year', 'to_year']))
        ->toBe(['name' => 'Fixture Cup', 'kind' => ScopeKind::Competition, 'entity_id' => entityId('Q600001'), 'from_year' => null, 'to_year' => null])
        ->and($scopes['fixture-nation']->only(['kind', 'entity_id']))->toBe(['kind' => ScopeKind::Nation, 'entity_id' => entityId('Q800001')])
        ->and($scopes['fixture-club']->only(['kind', 'entity_id']))->toBe(['kind' => ScopeKind::Club, 'entity_id' => entityId('Q700001')])
        ->and($scopes['fixture-league-90s']->only(['name', 'kind', 'entity_id', 'from_year', 'to_year']))
        ->toBe(['name' => 'Fixture League in the 90s', 'kind' => ScopeKind::Era, 'entity_id' => entityId('Q600002'), 'from_year' => 1990, 'to_year' => 1999]);

    // The cup scope is renamed, the era loses its end and the club scope leaves the pack.
    $report = syncFixturePack(withContexts([
        ['slug' => 'fixture-cup', 'name' => 'The Fixture Cup', 'kind' => 'competition', 'entity' => 'Q600001'],
        FIXTURE_SCOPES[1],
        ['slug' => 'fixture-league-90s', 'name' => 'Fixture League since 1990', 'kind' => 'era', 'entity' => 'Q600002', 'from_year' => 1990],
    ]));

    $after = Scope::query()->get()->keyBy('slug');
    expect($report->lines())->toContain('scopes: 2 updated, 1 unchanged')
        ->and($after)->toHaveCount(4)
        ->and($after['fixture-cup']->id)->toBe($scopes['fixture-cup']->id)
        ->and($after['fixture-cup']->name)->toBe('The Fixture Cup')
        ->and($after['fixture-league-90s']->id)->toBe($scopes['fixture-league-90s']->id)
        ->and($after['fixture-league-90s']->only(['name', 'from_year', 'to_year']))->toBe(['name' => 'Fixture League since 1990', 'from_year' => 1990, 'to_year' => null])
        ->and($after['fixture-club']->only(['id', 'name', 'kind', 'entity_id']))->toBe($scopes['fixture-club']->only(['id', 'name', 'kind', 'entity_id']));
});

/**
 * Changes to the fixture pack: its one Step by Step item with $fields replaced.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, Closure>
 */
function stepFields(array $fields): array
{
    return ['step_by_step' => function (array $puzzles) use ($fields) {
        $puzzles[0] = [...$puzzles[0], ...$fields];

        return $puzzles;
    }];
}

/**
 * The fixture entities' ids, ascending.
 *
 * @param  list<string>  $qids
 * @return list<int>
 */
function entityIds(array $qids): array
{
    $ids = array_map(entityId(...), $qids);
    sort($ids);

    return $ids;
}

it('writes a Step by Step item\'s difficulty, its tags and a tag row per tag', function () {
    syncFixturePack(stepFields(['difficulty' => 3, 'tags' => ['Q900001', 'Q700001', 'Q800001']]));

    $puzzle = seededPuzzle(Game::StepByStep, 'fixture-club');
    expect($puzzle->difficulty)->toBe(3)
        ->and($puzzle->tags)->toBe(['Q900001', 'Q700001', 'Q800001'])
        ->and(tagLinks($puzzle))->toBe(entityIds(['Q700001', 'Q800001', 'Q900001']))
        ->and(PuzzleEntity::query()->where('puzzle_id', $puzzle->id)->where('role', PuzzleEntityRole::Answer)->pluck('entity_id')->all())
        ->toBe([entityId('Q700001')])
        ->and(PuzzleEntity::query()->where('role', PuzzleEntityRole::Tag)
            ->whereIn('puzzle_id', Puzzle::query()->where('game', Game::StepByStep)->select('id'))->count())->toBe(3)
        // Of the other games only Quickfire and Associations have either.
        ->and(Puzzle::query()->whereNotIn('game', [Game::StepByStep, Game::Quickfire, Game::Associations])
            ->where(fn ($query) => $query->whereNotNull('difficulty')->orWhereNotNull('tags'))->count())->toBe(0);
});

it('updates the difficulty or tags of a played Step by Step puzzle in place', function (array $fields, int $difficulty, array $tags) {
    syncFixturePack();
    $played = seededPuzzle(Game::StepByStep, 'fixture-club');
    playPuzzle($played);

    $report = syncFixturePack(stepFields($fields));

    $current = seededPuzzle(Game::StepByStep, 'fixture-club');
    expect($current->id)->toBe($played->id)
        ->and($current->status)->toBe(PuzzleStatus::Published)
        ->and($current->difficulty)->toBe($difficulty)
        ->and($current->tags)->toBe($tags)
        ->and(tagLinks($current))->toBe(entityIds($tags))
        ->and(Puzzle::query()->where('game', Game::StepByStep)->count())->toBe(1)
        ->and($report->lines())->toContain('step_by_step: 1 updated');

    $again = null;
    $writes = contentWrites(function () use (&$again, $fields) {
        $again = syncFixturePack(stepFields($fields));
    });
    expect($writes)->toBe([])
        ->and($again?->lines())->toContain('step_by_step: 1 unchanged');
})->with([
    'difficulty' => [['difficulty' => 3], 3, ['Q700001', 'Q800001']],
    'tags' => [['tags' => ['Q700001', 'Q900002', 'Q800002']], 2, ['Q700001', 'Q900002', 'Q800002']],
]);

it('supersedes a played Step by Step puzzle whose clues changed, with the new difficulty and tags', function () {
    syncFixturePack();
    $played = seededPuzzle(Game::StepByStep, 'fixture-club');
    playPuzzle($played);

    $report = syncFixturePack(['step_by_step' => function (array $puzzles) {
        $puzzles[0]['steps'][0]['text'] = 'Another fixture clue';
        $puzzles[0]['difficulty'] = 1;
        $puzzles[0]['tags'] = ['Q700001'];

        return $puzzles;
    }]);

    $new = seededPuzzle(Game::StepByStep, 'fixture-club');
    expect($new->id)->not->toBe($played->id)
        ->and($new->supersedes_id)->toBe($played->id)
        ->and($new->difficulty)->toBe(1)
        ->and(tagLinks($new))->toBe(entityIds(['Q700001']))
        ->and($played->fresh()?->difficulty)->toBe(2)
        ->and(tagLinks($played))->toBe(entityIds(['Q700001', 'Q800001']))
        ->and($report->count('step_by_step', SyncReport::SUPERSEDED))->toBe(1);
});

it('leaves a generated puzzle with a pack item\'s key alone', function () {
    $generated = Puzzle::query()->create([
        'game' => Game::StepByStep, 'source' => PuzzleSource::Generated, 'status' => PuzzleStatus::Published,
        'label' => 'fixture-club', 'difficulty' => 3,
        'content' => ['steps' => array_map(fn (int $i) => "Generated clue $i", range(1, 7))],
        'solution' => ['answer' => ['text' => 'Generated answer', 'entity_id' => null], 'extra_aliases' => []],
    ]);
    $before = $generated->fresh()?->getAttributes();

    $report = syncFixturePack();

    expect($generated->fresh()?->getAttributes())->toBe($before)
        ->and(seededPuzzle(Game::StepByStep, 'fixture-club')->id)->not->toBe($generated->id)
        ->and($report->lines())->toContain('step_by_step: 1 created');

    // The key leaves the pack: only the seeded puzzle is retired.
    $report = syncFixturePack(stepFields(['key' => 'fixture-other']));

    expect($generated->fresh()?->getAttributes())->toBe($before)
        ->and($report->count('step_by_step', SyncReport::RETIRED))->toBe(1);
});

it('creates and updates a puzzle of another source with puzzleByKey()', function () {
    syncFixturePack();
    $seed = seededPuzzle(Game::StepByStep, 'fixture-club');
    $before = $seed->getAttributes();
    $content = $seed->content;
    $changed = ['steps' => array_map(fn (int $i) => "Generated clue $i", range(1, 7))];
    $run = fn (array $content, int $difficulty): string => app(ContentSync::class)->puzzleByKey(
        Game::StepByStep, PuzzleSource::Generated, 'fixture-club', $content, $seed->solution, null, null, $difficulty, ['Q700001'],
    );
    $generated = fn () => Puzzle::query()->where('source', PuzzleSource::Generated)->sole();

    expect($run($content, 3))->toBe(SyncReport::CREATED)
        ->and($generated()->only(['label', 'difficulty', 'tags']))->toBe(['label' => 'fixture-club', 'difficulty' => 3, 'tags' => ['Q700001']])
        ->and($run($content, 3))->toBe(SyncReport::UNCHANGED)
        ->and($run($changed, 3))->toBe(SyncReport::UPDATED)
        ->and($run($changed, 1))->toBe(SyncReport::UPDATED)
        ->and($generated()->difficulty)->toBe(1)
        ->and($seed->fresh()?->getAttributes())->toBe($before);
});

it('content:sync --dry-run fails on a Step by Step item and writes nothing', function (Closure $change, string $error) {
    $dir = ContentPackFixture::make(['step_by_step' => function (array $puzzles) use ($change) {
        $puzzles[0] = $change($puzzles[0]);

        return $puzzles;
    }]);

    $this->artisan('content:sync', ['--dry-run' => true, '--path' => $dir])->expectsOutputToContain($error)->assertFailed();

    expect(array_sum(contentRowCounts()))->toBe(0);
})->with([
    'no difficulty' => [fn (array $item) => array_diff_key($item, ['difficulty' => true]), 'step_by_step.json: "fixture-club" needs a difficulty'],
    'difficulty 4' => [fn (array $item) => [...$item, 'difficulty' => 4], 'step_by_step.json: "fixture-club" difficulty must be 1, 2 or 3'],
    'no tags' => [fn (array $item) => array_diff_key($item, ['tags' => true]), 'step_by_step.json: "fixture-club" needs tags'],
    '6 steps' => [fn (array $item) => [...$item, 'steps' => array_slice($item['steps'], 0, 6)], 'step_by_step.json: "fixture-club" needs exactly 7 steps'],
]);

it('content:sync --dry-run passes on the committed pack and writes nothing', function () {
    $this->artisan('content:sync', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();

    expect(array_sum(contentRowCounts()))->toBe(0);
});

it('gives the Zidane and Ajax puzzles of the committed pack their difficulty and tags', function (string $key, array $tags) {
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);

    app(ContentSync::class)->run(ContentPack::load(config('content.path')));

    $puzzle = seededPuzzle(Game::StepByStep, $key);
    expect($puzzle->difficulty)->toBe(1)
        ->and($puzzle->tags)->toBe($tags)
        ->and(tagLinks($puzzle))->toBe(entityIds($tags));
})->with([
    'zinedine-zidane' => ['zinedine-zidane', ['Q1835', 'Q142', 'Q8682', 'Q19317', 'Q18756']],
    'ajax' => ['ajax', ['Q81888', 'Q55', 'Q18756']],
]);

it('content:sync --dry-run fails on a Quickfire item without a valid difficulty or without tags and writes nothing', function (Closure $change, string $error) {
    $dir = ContentPackFixture::make(['quickfire' => function (array $items) use ($change) {
        $items[0] = $change($items[0]);

        return $items;
    }]);
    $before = contentRowCounts();

    $this->artisan('content:sync', ['--dry-run' => true, '--path' => $dir])
        ->expectsOutputToContain("quickfire.json: \"fixture-question-one\" $error")
        ->assertFailed();

    expect(contentRowCounts())->toBe($before);
})->with([
    'no difficulty' => [fn (array $item) => array_diff_key($item, ['difficulty' => true]), 'needs a difficulty'],
    'difficulty outside 1 to 3' => [fn (array $item) => [...$item, 'difficulty' => 4], 'difficulty must be 1, 2 or 3'],
    'no tags' => [fn (array $item) => array_diff_key($item, ['tags' => true]), 'needs tags'],
]);

it('updates a changed difficulty or changed tags of a played puzzle in place, and is unchanged on the next sync', function (array $changed) {
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);
    $change = ['quickfire' => function (array $items) use ($changed) {
        $items[0] = [...$items[0], ...$changed];

        return $items;
    }];

    $report = syncFixturePack($change);

    $current = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    $tags = $changed['tags'] ?? $played->tags;
    expect($current->id)->toBe($played->id)
        ->and($current->status)->toBe(PuzzleStatus::Published)
        ->and($current->supersedes_id)->toBeNull()
        ->and($current->difficulty)->toBe($changed['difficulty'] ?? 1)
        ->and($current->tags)->toBe($tags)
        ->and(tagLinks($current))->toBe(Entity::query()->whereIn('wikidata_qid', $tags)->orderBy('id')->pluck('id')->all())
        ->and(Puzzle::query()->where('game', Game::Quickfire)->count())->toBe(11)
        ->and($report->count('quickfire', SyncReport::UPDATED))->toBe(1)
        ->and($report->count('quickfire', SyncReport::UNCHANGED))->toBe(10)
        ->and($report->count('quickfire', SyncReport::SUPERSEDED))->toBe(0);

    $again = null;
    $writes = contentWrites(function () use (&$again, $change) {
        $again = syncFixturePack($change);
    });

    expect($writes)->toBe([])
        ->and($again->count('quickfire', SyncReport::UNCHANGED))->toBe(11)
        ->and($again->changed())->toBeFalse();
})->with([
    'difficulty' => [['difficulty' => 3]],
    'another tag' => [['tags' => ['Q900001', 'Q700001']]],
    'a tag less' => [['tags' => ['Q800001']]],
    'both' => [['difficulty' => 2, 'tags' => ['Q900002']]],
]);

it('supersedes a played puzzle whose content changed together with its difficulty and tags, and the new row has them', function () {
    syncFixturePack();
    $played = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    playPuzzle($played);

    $report = syncFixturePack(['quickfire' => function (array $items) {
        $items[0] = [...$items[0], 'question' => 'Which fixture option is correct?', 'difficulty' => 3, 'tags' => ['Q700001']];

        return $items;
    }]);

    $new = seededPuzzle(Game::Quickfire, 'fixture-question-one');
    expect($new->supersedes_id)->toBe($played->id)
        ->and($new->difficulty)->toBe(3)
        ->and($new->tags)->toBe(['Q700001'])
        ->and(tagLinks($new))->toBe([entityId('Q700001')])
        ->and($played->fresh()?->difficulty)->toBe(1)
        ->and($played->fresh()?->tags)->toBe(['Q900001', 'Q800001'])
        ->and($report->count('quickfire', SyncReport::SUPERSEDED))->toBe(1);
});

/**
 * A pack directory with quickfire-generated.json holding one question per key.
 *
 * @param  list<string>  $keys
 */
function packDirWithGenerated(array $keys): string
{
    $items = array_map(fn (string $key) => [
        'key' => $key, 'context' => null, 'question' => "Which generated option of $key is right?",
        'options' => ['Gen A', 'Gen B', 'Gen C', 'Gen D'], 'answer' => 'Gen C', 'facts_as_of' => null,
        'difficulty' => 2, 'tags' => ['Q700001', 'Q123456789'],
        'sources' => [['url' => 'https://example.org/gen/first'], ['url' => 'https://example.com/gen/second']],
    ], $keys);

    return ContentPackFixture::make(extra: ['quickfire-generated.json' => json_encode($items, JSON_THROW_ON_ERROR)]);
}

it('syncs quickfire-generated.json like the rest of the pack and retires an item whose key leaves it', function () {
    $sync = fn (array $keys) => app(ContentSync::class)->run(ContentPack::load(packDirWithGenerated($keys)));

    $report = $sync(['gen-one', 'gen-two']);

    $one = seededPuzzle(Game::Quickfire, 'gen-one');
    $two = seededPuzzle(Game::Quickfire, 'gen-two');
    expect($report->count('quickfire', SyncReport::CREATED))->toBe(13)
        ->and($one->status)->toBe(PuzzleStatus::Published)
        ->and($one->content)->toEqual(['question' => 'Which generated option of gen-one is right?', 'options' => ['Gen A', 'Gen B', 'Gen C', 'Gen D']])
        ->and($one->solution)->toBe(['answer_index' => 2])
        ->and($one->difficulty)->toBe(2)
        ->and($one->tags)->toBe(['Q700001', 'Q123456789'])
        // Q123456789 is no entity here: no row until it is one.
        ->and(tagLinks($one))->toBe([entityId('Q700001')]);

    $again = null;
    $writes = contentWrites(function () use (&$again, $sync) {
        $again = $sync(['gen-one', 'gen-two']);
    });
    expect($writes)->toBe([])
        ->and($again->count('quickfire', SyncReport::UNCHANGED))->toBe(13);

    $report = $sync(['gen-one']);
    expect($two->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($one->fresh()?->status)->toBe(PuzzleStatus::Published)
        ->and($report->count('quickfire', SyncReport::RETIRED))->toBe(1)
        ->and($report->count('quickfire', SyncReport::UNCHANGED))->toBe(12);

    // Without the file every generated puzzle is retired; the hand-written ones stay.
    $report = syncFixturePack();
    expect($one->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($report->count('quickfire', SyncReport::RETIRED))->toBe(1)
        ->and($report->count('quickfire', SyncReport::UNCHANGED))->toBe(11)
        ->and(Puzzle::query()->where('game', Game::Quickfire)->where('status', PuzzleStatus::Published)->count())->toBe(11);
});

/**
 * A published Associations puzzle of source generated (what content:generate-associations used to write), a copy of the
 * seed puzzle $seedLabel, labelled $label.
 */
function generatedAssociationsPuzzle(string $label, string $seedLabel = 'fixture-association'): Puzzle
{
    $puzzle = seededPuzzle(Game::Associations, $seedLabel)->replicate(['id', 'created_at', 'updated_at']);
    $puzzle->fill(['source' => PuzzleSource::Generated, 'label' => $label, 'status' => PuzzleStatus::Published]);
    $puzzle->save();

    return $puzzle;
}

it('retires every generated Associations puzzle', function () {
    syncFixturePack();
    $one = generatedAssociationsPuzzle('club-q1-q2-q3-q4-q5');
    $two = generatedAssociationsPuzzle('club-q6-q7-q8-q9-q10');

    $report = syncFixturePack();

    expect($one->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($two->fresh()?->status)->toBe(PuzzleStatus::Retired)
        ->and($report->count('associations', SyncReport::RETIRED))->toBe(2)
        ->and(seededPuzzle(Game::Associations, 'fixture-association')->status)->toBe(PuzzleStatus::Published)
        ->and(syncFixturePack()->count('associations', SyncReport::RETIRED))->toBe(0);
});

it('retires a generated Associations puzzle on a dry run in the report only', function () {
    syncFixturePack();
    $generated = generatedAssociationsPuzzle('club-q1-q2-q3-q4-q5');

    $report = syncFixturePack(dryRun: true);

    expect($report->count('associations', SyncReport::RETIRED))->toBe(1)
        ->and($generated->fresh()?->status)->toBe(PuzzleStatus::Published);
});

it('leaves generated Connections and Step by Step puzzles published', function () {
    syncFixturePack();
    $others = [];
    foreach ([[Game::Connections, 'fixture-player-nation'], [Game::StepByStep, 'fixture-club']] as [$game, $seedLabel]) {
        $copy = seededPuzzle($game, $seedLabel)->replicate(['id', 'created_at', 'updated_at']);
        $copy->fill(['source' => PuzzleSource::Generated, 'label' => "generated-$seedLabel", 'status' => PuzzleStatus::Published]);
        $copy->save();
        $others[] = $copy;
    }

    syncFixturePack();

    foreach ($others as $puzzle) {
        expect($puzzle->fresh()?->status)->toBe(PuzzleStatus::Published);
    }
});

it('prints no associations-generated line', function () {
    $exit = Artisan::call('content:sync', ['--dry-run' => true, '--path' => ContentPackFixture::make()]);

    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->not->toContain('associations-generated')
        ->and($output)->toContain('associations: 1 created');
});

it('ignores an associations-generated.json in the pack directory', function () {
    $dir = ContentPackFixture::make(extra: ['associations-generated.json' => '{"key": "x"}']);

    $exit = Artisan::call('content:sync', ['--path' => $dir]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->not->toContain('associations-generated')
        ->and(Puzzle::query()->where('source', PuzzleSource::Generated)->count())->toBe(0);
});

it('never picks a retired Associations puzzle', function () {
    syncFixturePack();
    $generated = generatedAssociationsPuzzle('club-q1-q2-q3-q4-q5');
    $seed = seededPuzzle(Game::Associations, 'fixture-association');

    syncFixturePack();

    expect($generated->fresh()?->status)->toBe(PuzzleStatus::Retired);
    foreach (range(1, 20) as $i) {
        expect(app(AssociationsRound::class)->prepare()['puzzle_ids'])->toBe([$seed->id]);
    }
});

it('has no content:generate-associations command', function () {
    expect(array_keys(Artisan::all()))->not->toContain('content:generate-associations');
});
