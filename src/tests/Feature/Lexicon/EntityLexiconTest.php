<?php

use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\EntityKind;
use App\Enums\LexiconSource;
use App\Enums\SuggestionStatus;
use App\Lexicon\EntityLexicon;
use App\Models\Entity;
use App\Models\LexiconWord;
use App\Models\User;
use App\Models\WordSuggestion;
use Database\Seeders\CatalogueSeeder;
use Database\Seeders\ContentPackSeeder;
use Database\Seeders\LexiconSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// The words of footballers, clubs and nations derived from the catalogue snapshot into lexicon_words (issue #85), on
// the fixture snapshot tests/Fixtures/catalogue/lexicon with the live pack's hand-written files (no generated items,
// which no test here reads): the valid fixture plus Q379 František Plánička, Q624 Alessandro Del Piero (names.jsonl:
// Pinturicchio), Q194149 Alex Oxlade-Chamberlain and Q3808786 Yago Del Piero, each with a spell at Arsenal (Q9617, a
// club of an edition), and Q990305 Fixture Outsider, whose only club (Q990204) played in none.

beforeEach(function () {
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);
});

afterEach(function () {
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

/** The entity words of the fixture snapshot: what it derives that words.json does not hold. */
const LEXICON_FIXTURE_WORDS = [
    'ARGENTINA', 'BELGIUM', 'BRAZIL', 'CESC', 'CROATIA', 'DEBRUYNE', 'DELPIERO', 'DIMARIA', 'EGYPT', 'ENGLAND',
    'FABREGAS', 'FRANCE', 'GERMANY', 'IBRA', 'IBRAHIMOVIC', 'ITALY', 'LIVERPOOL', 'MBAPPE', 'NETHERLANDS', 'NORWAY',
    'PINTURICCHIO', 'PLANICKA', 'POLAND', 'SERBIA', 'SPAIN', 'SWEDEN', 'VANDIJK', 'ZLATAN',
];

/**
 * A copy of the lexicon fixture snapshot with $changes (see CatalogueFixture::make()).
 *
 * @param  array<string, (callable(list<array<string, mixed>>): list<mixed>)|null>  $changes
 */
function lexiconSnapshot(array $changes = []): string
{
    return CatalogueFixture::make($changes, from: '../lexicon');
}

/** The lines without the entities $qids. */
function without(string ...$qids): Closure
{
    return fn (array $lines) => array_values(array_filter($lines, fn (array $line) => ! in_array($line['qid'], $qids, true)));
}

/** The lines with $set merged into the entity $qid. */
function changed(string $qid, array $set): Closure
{
    return fn (array $lines) => array_map(fn (array $line) => $line['qid'] === $qid ? array_replace($line, $set) : $line, $lines);
}

/** The lines with one more person at Arsenal (or $team), kept in QID order. */
function withPerson(string $qid, string $name, ?string $nation = null, string $team = 'Q9617'): Closure
{
    return function (array $lines) use ($qid, $name, $nation, $team) {
        $lines[] = [
            'qid' => $qid, 'name' => $name, 'born' => null, 'nation' => $nation, 'position' => null,
            'spells' => [['team' => $team, 'start' => null, 'end' => null, 'loan' => false, 'league_apps' => null, 'league_goals' => null, 'ref' => "$qid\$fixture-spell-1", 'retrieved' => '2026-12-01']],
            'sitelinks' => 40,
        ];
        usort($lines, fn (array $a, array $b) => (int) mb_substr($a['qid'], 1) <=> (int) mb_substr($b['qid'], 1));

        return $lines;
    };
}

/** The names.jsonl lines with the names of $qid added, kept in QID order. */
function withNames(string $qid, string ...$names): Closure
{
    return function (array $lines) use ($qid, $names) {
        $lines = array_values(array_filter($lines, fn (array $line) => $line['qid'] !== $qid));
        $lines[] = ['qid' => $qid, 'names' => $names];
        usort($lines, fn (array $a, array $b) => (int) mb_substr($a['qid'], 1) <=> (int) mb_substr($b['qid'], 1));

        return $lines;
    };
}

/** The pack's entities and words, so the pack words are there before the derivation. */
function seedPack(): void
{
    test()->seed(ContentPackSeeder::class);
}

function derive(?string $dir = null, bool $dryRun = false): SyncReport
{
    return app(EntityLexicon::class)->derive($dir ?? lexiconSnapshot(), $dryRun);
}

/** @return array<string, mixed>|null the columns of the row of $word */
function wordRow(string $word): ?array
{
    $row = LexiconWord::query()->where('word', $word)->first();

    return $row === null ? null : [
        'word' => $row->word, 'display' => $row->display, 'length' => $row->length, 'source' => $row->source,
        'entity_id' => $row->entity_id, 'enabled' => $row->enabled,
    ];
}

/** @return list<string> */
function entityWords(): array
{
    return LexiconWord::query()->where('source', LexiconSource::Entity)->orderBy('word')->pluck('word')->all();
}

/** @return list<array<string, mixed>> every row of lexicon_words, every column */
function lexiconRows(): array
{
    return DB::table('lexicon_words')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
}

/**
 * The SQL of every insert, update and delete of lexicon_words $callback sent.
 *
 * @return list<string>
 */
function lexiconWrites(Closure $callback): array
{
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace)\b.*?`lexicon_words`/is', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $callback();

    return $writes;
}

function lexiconEntityId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

it('derives exactly the words of the notable people, clubs and nations of the snapshot', function () {
    seedPack();

    $report = derive();

    expect(entityWords())->toBe(LEXICON_FIXTURE_WORDS)
        ->and(LexiconWord::query()->where('source', LexiconSource::Entity)->where('enabled', true)->count())->toBe(count(LEXICON_FIXTURE_WORDS))
        ->and($report->lines())->toBe(['entity_words: '.count(LEXICON_FIXTURE_WORDS).' created']);
});

it('writes DELPIERO as an entity word with the display name Alessandro Del Piero', function () {
    $this->seed(ContentPackSeeder::class);
    $this->seed(CatalogueSeeder::class);
    $dir = lexiconSnapshot(['people' => without('Q3808786')]);
    app(App\Catalogue\CatalogueSync::class)->run(App\Catalogue\CatalogueSnapshot::load($dir));

    derive($dir);

    expect(wordRow('DELPIERO'))->toBe([
        'word' => 'DELPIERO', 'display' => 'Alessandro Del Piero', 'length' => 8, 'source' => LexiconSource::Entity,
        'entity_id' => lexiconEntityId('Q624'), 'enabled' => true,
    ])->and(lexiconEntityId('Q624'))->toBeGreaterThan(0);
});

it('writes PLANICKA for František Plánička, accents removed, with the display name as written', function () {
    seedPack();

    derive();

    expect(wordRow('PLANICKA'))->toMatchArray(['display' => 'František Plánička', 'source' => LexiconSource::Entity, 'enabled' => true]);
});

it('joins a surname particle to the family name: VANDIJK, DEBRUYNE and DIMARIA, never DIJK, BRUYNE or MARIA', function () {
    seedPack();

    derive();

    expect(LexiconWord::query()->whereIn('word', ['VANDIJK', 'DEBRUYNE', 'DIMARIA'])->count())->toBe(3)
        ->and(LexiconWord::query()->whereIn('word', ['DIJK', 'BRUYNE', 'MARIA'])->count())->toBe(0);
});

it('takes the last token alone when a surname with its particle is over 12 letters: NISTELROOY for van Nistelrooy', function () {
    seedPack();

    derive(lexiconSnapshot(['people' => withPerson('Q990306', 'Ruud van Nistelrooy', 'Q55')]));

    expect(wordRow('NISTELROOY'))->toMatchArray(['display' => 'Ruud van Nistelrooy'])
        ->and(LexiconWord::query()->where('word', 'like', 'VANNIST%')->count())->toBe(0);
});

it('writes no row for a name that gives fewer than 2 or more than 12 letters', function () {
    seedPack();

    derive(lexiconSnapshot([
        'people' => withPerson('Q990306', 'Fixture O'),
        'names' => withNames('Q990306', 'Q', 'Abcdefghijklm'),
    ]));

    // Alex Oxlade-Chamberlain (Q194149): 17 letters.
    expect(LexiconWord::query()->whereIn('word', ['O', 'Q'])->count())->toBe(0)
        ->and(LexiconWord::query()->where('word', 'like', 'OXLADE%')->orWhere('word', 'like', 'CHAMBERLAIN')->orWhere('word', 'like', 'ABCDEFG%')->count())->toBe(0)
        ->and(entityWords())->toBe(LEXICON_FIXTURE_WORDS);
});

it('writes no row for a person or club outside the notable subset', function () {
    seedPack();

    derive(lexiconSnapshot(['names' => fn (array $lines) => withNames('Q990204', 'Wanderers')(withNames('Q9617', 'Gunners')($lines))]));

    // Fixture Outsider and Gianluigi Buffon played only for clubs of no edition; Fixture Wanderers (Q990204) is one.
    expect(LexiconWord::query()->whereIn('word', ['OUTSIDER', 'BUFFON', 'WANDERERS', 'LEWANDOWSKI', 'BARCELONA'])->count())->toBe(0)
        ->and(wordRow('GUNNERS'))->toMatchArray(['display' => 'Arsenal']);
});

it('counts a club of an openfootball match as notable, and a person with only a national team spell', function () {
    seedPack();

    derive(lexiconSnapshot(['editions' => null, 'people' => withPerson('Q990306', 'Fixture Nationalist', null, 'Q990401')]));

    // Arsenal only through its openfootball matches here: its people are still notable.
    expect(wordRow('PLANICKA'))->not->toBeNull()
        ->and(wordRow('NATIONALIST'))->not->toBeNull()
        ->and(wordRow('MBAPPE'))->not->toBeNull();
});

it('takes the pack name and pack aliases of a pack entity, not the snapshot name', function () {
    seedPack();

    derive(lexiconSnapshot(['people' => changed('Q133903', ['name' => 'Virgil Renamed'])]));

    expect(wordRow('VANDIJK'))->toMatchArray(['display' => 'Virgil van Dijk'])
        ->and(wordRow('RENAMED'))->toBeNull()
        // A pack alias of one word.
        ->and(wordRow('ZLATAN'))->toMatchArray(['display' => 'Zlatan Ibrahimović']);
});

it('sets entity_id only for a word that exactly one entity produces', function () {
    seedPack();
    $dir = lexiconSnapshot();
    app(App\Catalogue\CatalogueSync::class)->run(App\Catalogue\CatalogueSnapshot::load($dir));

    derive($dir);

    // DELPIERO: Q624 and Q3808786. The display is that of the lower QID number.
    expect(wordRow('DELPIERO'))->toMatchArray(['entity_id' => null, 'display' => 'Alessandro Del Piero'])
        ->and(wordRow('PLANICKA')['entity_id'])->toBe(lexiconEntityId('Q379'))
        ->and(wordRow('PINTURICCHIO')['entity_id'])->toBe(lexiconEntityId('Q624'))
        ->and(wordRow('LIVERPOOL')['entity_id'])->toBe(lexiconEntityId('Q1130849'))
        ->and(wordRow('NORWAY')['entity_id'])->toBe(lexiconEntityId('Q20'))
        // The family name and a one-word alias of one person are one producer: IBRAHIMOVIC.
        ->and(wordRow('IBRAHIMOVIC')['entity_id'])->toBe(lexiconEntityId('Q46896'))
        ->and(Entity::query()->where('kind', EntityKind::Person)->count())->toBeGreaterThan(0);
});

it('leaves entity_id empty for an entity that is not in the database', function () {
    seedPack();

    derive();

    // PLANICKA is not a pack entity and no catalogue sync ran; Virgil van Dijk is in the pack.
    expect(wordRow('PLANICKA')['entity_id'])->toBeNull()
        ->and(wordRow('VANDIJK')['entity_id'])->toBe(lexiconEntityId('Q133903'));
});

it('cuts the display name to 60 characters', function () {
    seedPack();
    $name = 'Fixture '.str_repeat('Ünited ', 10).'Longname';

    derive(lexiconSnapshot(['people' => withPerson('Q990306', $name)]));

    expect(wordRow('LONGNAME')['display'])->toBe(mb_substr($name, 0, 60))
        ->and(mb_strlen(wordRow('LONGNAME')['display']))->toBe(60);
});

it('keeps the source of a word that is in words.json', function () {
    seedPack();
    $before = LexiconWord::query()->orderBy('id')->get()->map->only(['word', 'display', 'source', 'entity_id', 'enabled'])->all();

    derive();

    // ARSENAL, CHELSEA, POGBA and SALAH derive too.
    expect(wordRow('SALAH'))->toMatchArray(['source' => LexiconSource::Seed, 'display' => 'SALAH', 'entity_id' => null])
        ->and(wordRow('ARSENAL'))->toMatchArray(['source' => LexiconSource::Seed])
        ->and(LexiconWord::query()->where('source', LexiconSource::Seed)->orderBy('id')->get()->map->only(['word', 'display', 'source', 'entity_id', 'enabled'])->all())->toBe($before);
});

it('never touches a term, a suggestion or an enabled seed word, enabled or not', function (LexiconSource $source, bool $enabled) {
    LexiconWord::query()->create(['word' => 'PLANICKA', 'display' => 'Kept', 'length' => 8, 'source' => $source, 'enabled' => $enabled]);

    derive();

    expect(wordRow('PLANICKA'))->toMatchArray(['display' => 'Kept', 'source' => $source, 'enabled' => $enabled]);
})->with([
    'enabled seed' => [LexiconSource::Seed, true],
    'enabled term' => [LexiconSource::Term, true],
    'disabled term' => [LexiconSource::Term, false],
    'enabled suggestion' => [LexiconSource::Suggestion, true],
    'disabled suggestion' => [LexiconSource::Suggestion, false],
]);

it('takes over a disabled seed word that derives as an enabled entity word', function () {
    LexiconWord::query()->create(['word' => 'PLANICKA', 'display' => 'PLANICKA', 'length' => 8, 'source' => LexiconSource::Seed, 'enabled' => false]);
    LexiconWord::query()->create(['word' => 'NOTDERIVED', 'display' => 'NOTDERIVED', 'length' => 10, 'source' => LexiconSource::Seed, 'enabled' => false]);

    $report = derive();

    expect(wordRow('PLANICKA'))->toMatchArray(['display' => 'František Plánička', 'source' => LexiconSource::Entity, 'enabled' => true])
        ->and(wordRow('NOTDERIVED'))->toMatchArray(['source' => LexiconSource::Seed, 'enabled' => false])
        ->and($report->count('entity_words', SyncReport::ENABLED))->toBe(1);
});

it('disables an entity word that a later snapshot no longer derives, keeps its row and enables it again', function () {
    seedPack();
    derive();
    $id = LexiconWord::query()->where('word', 'PLANICKA')->value('id');

    $report = derive(lexiconSnapshot(['people' => without('Q379')]));

    expect(wordRow('PLANICKA'))->toMatchArray(['source' => LexiconSource::Entity, 'enabled' => false, 'display' => 'František Plánička'])
        ->and(LexiconWord::query()->where('word', 'PLANICKA')->value('id'))->toBe($id)
        ->and($report->lines())->toBe(['entity_words: 1 disabled, '.(count(LEXICON_FIXTURE_WORDS) - 1).' unchanged']);

    $report = derive();

    expect(wordRow('PLANICKA')['enabled'])->toBeTrue()
        ->and($report->count('entity_words', SyncReport::ENABLED))->toBe(1);
});

it('updates the display name and entity of an entity word when they differ', function () {
    seedPack();
    $dir = lexiconSnapshot();
    derive($dir);
    app(App\Catalogue\CatalogueSync::class)->run(App\Catalogue\CatalogueSnapshot::load($dir));

    // The sync stored the entities, so the words of one producer now get it; Q379 is renamed too.
    $report = derive(lexiconSnapshot(['people' => changed('Q379', ['name' => 'Frantisek Planicka'])]));

    expect(wordRow('PLANICKA'))->toMatchArray(['display' => 'Frantisek Planicka', 'entity_id' => lexiconEntityId('Q379')])
        ->and($report->count('entity_words', SyncReport::UPDATED))->toBeGreaterThan(1)
        ->and($report->count('entity_words', SyncReport::CREATED))->toBe(0);
});

it('changes no row on a second run of an unchanged snapshot', function () {
    seedPack();
    $dir = lexiconSnapshot();
    app(App\Catalogue\CatalogueSync::class)->run(App\Catalogue\CatalogueSnapshot::load($dir));
    derive($dir);
    $before = lexiconRows();
    $this->travel(5)->minutes();

    $report = null;
    $writes = lexiconWrites(function () use ($dir, &$report) {
        $report = derive($dir);
    });

    expect($writes)->toBe([])
        ->and(lexiconRows())->toBe($before)
        ->and($report->changed())->toBeFalse()
        ->and($report->lines())->toBe(['entity_words: '.count(LEXICON_FIXTURE_WORDS).' unchanged']);
});

it('reports what it would do on a dry run and writes nothing', function () {
    seedPack();
    $before = lexiconRows();

    $report = null;
    $writes = lexiconWrites(function () use (&$report) {
        $report = derive(dryRun: true);
    });

    expect($writes)->toBe([])
        ->and(lexiconRows())->toBe($before)
        ->and($report->count('entity_words', SyncReport::CREATED))->toBe(count(LEXICON_FIXTURE_WORDS));
});

it('notes how many entities and words it derived from', function () {
    seedPack();

    $notes = derive()->notes();

    // 32 words, 4 of them in words.json; DELPIERO has two producers.
    expect($notes)->toHaveCount(2)
        ->and($notes[0])->toMatch('/^notable: \d+ people \(\d+ without a family word\), \d+ clubs, 17 nations$/')
        ->and($notes[1])->toBe('words: 32 derived, 4 in the list from another source, 28 entity words, 1 of them with several producers');
});

it('refuses a directory without the required snapshot files and disables nothing', function () {
    seedPack();
    derive();
    $before = lexiconRows();

    expect(fn () => derive(lexiconSnapshot(['people' => null])))->toThrow(InvalidArgumentException::class, 'people.jsonl')
        ->and(lexiconRows())->toBe($before);

    $this->artisan('lexicon:derive', ['--path' => '/nowhere'])->expectsOutputToContain('nations.jsonl')->assertFailed();
    expect(lexiconRows())->toBe($before);
});

it('lexicon:derive derives the configured or given snapshot and --dry-run writes nothing', function () {
    seedPack();
    $dir = lexiconSnapshot();

    $this->artisan('lexicon:derive', ['--path' => $dir, '--dry-run' => true])
        ->expectsOutputToContain('Dry run: nothing was written.')
        ->expectsOutputToContain('entity_words: 28 created')
        ->assertSuccessful();
    expect(entityWords())->toBe([]);

    config(['content.catalogue_path' => $dir]);
    $this->artisan('lexicon:derive')
        ->expectsOutputToContain('entity_words: 28 created')
        ->expectsOutputToContain('words: 32 derived')
        ->assertSuccessful();
    expect(entityWords())->toBe(LEXICON_FIXTURE_WORDS);
});

it('catalogue:sync derives the words after a sync, not on a dry run or a skipped one', function () {
    seedPack();
    $dir = lexiconSnapshot();

    $this->artisan('catalogue:sync', ['--path' => $dir, '--dry-run' => true])
        ->doesntExpectOutputToContain('entity_words')
        ->assertSuccessful();
    expect(entityWords())->toBe([]);

    $this->artisan('catalogue:sync', ['--path' => $dir])->expectsOutputToContain('entity_words: 28 created')->assertSuccessful();
    // The words are derived after the sync stored the entities.
    expect(entityWords())->toBe(LEXICON_FIXTURE_WORDS)
        ->and(wordRow('PLANICKA')['entity_id'])->toBe(lexiconEntityId('Q379'));

    $this->artisan('catalogue:sync', ['--path' => $dir])
        ->expectsOutputToContain('skipped')
        ->doesntExpectOutputToContain('entity_words')
        ->assertSuccessful();
});

it('content:sync derives the words after a sync, never on a dry run', function () {
    config(['content.catalogue_path' => lexiconSnapshot()]);

    $this->artisan('content:sync', ['--dry-run' => true])->doesntExpectOutputToContain('entity_words')->assertSuccessful();
    expect(entityWords())->toBe([]);

    $this->artisan('content:sync')->expectsOutputToContain('entity_words: 28 created')->assertSuccessful();
    expect(entityWords())->toBe(LEXICON_FIXTURE_WORDS);
});

it('content:sync lets a word that left the pack stay as an entity word', function () {
    config(['content.catalogue_path' => lexiconSnapshot()]);
    $this->artisan('content:sync')->assertSuccessful();
    $words = json_decode((string) file_get_contents(database_path('content/words.json')), true);
    $pack = livePackCopy(['words.json' => json_encode(array_values(array_diff($words, ['SALAH'])))]);

    $this->artisan('content:sync', ['--path' => $pack])->assertSuccessful();

    expect(wordRow('SALAH'))->toMatchArray(['source' => LexiconSource::Entity, 'enabled' => true, 'display' => 'Mohamed Salah']);
});

/**
 * A copy of the configured pack (the live one's hand-written files) with the files of $replace replaced.
 *
 * @param  array<string, string>  $replace  content by file name
 */
function livePackCopy(array $replace): string
{
    $dir = ContentPackFixture::make();
    foreach (glob(config('content.path').'/*.json') ?: [] as $file) {
        copy($file, "$dir/".basename($file));
    }
    foreach ($replace as $name => $content) {
        file_put_contents("$dir/$name", $content);
    }

    return $dir;
}

it('turns an entity word the pack lists into a seed word, so it can seed a board and leave the pack again', function (bool $enabled) {
    $entity = app(App\Catalogue\EntityWriter::class)->create(EntityKind::Person, 'Fixture Striker');
    LexiconWord::query()->create(['word' => 'STRIKER', 'display' => 'Fixture Striker', 'length' => 7, 'source' => LexiconSource::Entity, 'entity_id' => $entity->id, 'enabled' => $enabled]);

    $report = app(ContentSync::class)->run(ContentPack::load(ContentPackFixture::make(['words' => fn (array $words) => [...$words, 'STRIKER']])));

    expect(wordRow('STRIKER'))->toBe([
        'word' => 'STRIKER', 'display' => 'STRIKER', 'length' => 7, 'source' => LexiconSource::Seed, 'entity_id' => null, 'enabled' => true,
    ])->and($report->count('words', $enabled ? SyncReport::UPDATED : SyncReport::ENABLED))->toBe(1);

    app(ContentSync::class)->run(ContentPack::load(ContentPackFixture::make()));

    expect(wordRow('STRIKER'))->toMatchArray(['source' => LexiconSource::Seed, 'enabled' => false]);
})->with(['enabled' => true, 'disabled' => false]);

it('leaves exactly one row for a word with a pending suggestion that becomes an entity word, and the suggestion alone', function () {
    seedPack();
    $suggestion = WordSuggestion::query()->create(['user_id' => User::factory()->create()->id, 'word' => 'PLANICKA']);

    derive();
    derive();

    expect(LexiconWord::query()->where('word', 'PLANICKA')->count())->toBe(1)
        ->and(wordRow('PLANICKA'))->toMatchArray(['source' => LexiconSource::Entity, 'enabled' => true])
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Pending)
        ->and(WordSuggestion::query()->count())->toBe(1);
});

it('db:seed twice writes the entity words once; the second run changes none', function () {
    config(['content.catalogue_path' => lexiconSnapshot()]);

    expect(Artisan::call('db:seed', ['--force' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('entity_words: 28 created')
        ->and(entityWords())->toBe(LEXICON_FIXTURE_WORDS)
        ->and(wordRow('PLANICKA')['entity_id'])->toBe(lexiconEntityId('Q379'));

    $before = lexiconRows();
    $this->travel(5)->minutes();
    $writes = lexiconWrites(function () {
        // The catalogue is skipped as unchanged; the words are derived all the same.
        $this->artisan('db:seed', ['--force' => true])
            ->expectsOutputToContain('Catalogue snapshot unchanged since the last sync')
            ->expectsOutputToContain('entity_words: 28 unchanged')
            ->assertSuccessful();
    });

    expect($writes)->toBe([])
        ->and(lexiconRows())->toBe($before);
});

it('db:seed runs LexiconSeeder after the catalogue', function () {
    config(['content.catalogue_path' => lexiconSnapshot()]);
    seedPack();

    $this->artisan('db:seed', ['--class' => LexiconSeeder::class, '--force' => true])
        ->expectsOutputToContain('entity_words: 28 created')
        ->assertSuccessful();

    expect(entityWords())->toBe(LEXICON_FIXTURE_WORDS);
});
