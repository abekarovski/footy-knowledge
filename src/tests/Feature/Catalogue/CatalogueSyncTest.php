<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync;
use App\Catalogue\EntityWriter;
use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\AliasType;
use App\Enums\Confederation;
use App\Enums\EntityKind;
use App\Enums\Position;
use App\Enums\SpellRole;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\Nation;
use App\Models\Person;
use App\Models\Spell;
use App\Models\Stadium;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// The pack (config content.path) is the live one, database/content: of its 54 entities, the 49 that are not
// competitions are all in the fixture snapshot, and three of its five competitions (Q9448, Q18756, Q19317). The other
// files of the fixture snapshot are tested in CatalogueSyncFactsTest.

afterEach(function () {
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

/** Syncs the live content pack, as ContentPackSeeder does before CatalogueSeeder. */
function syncLivePack(): void
{
    app(ContentSync::class)->run(ContentPack::load(config('content.path')));
}

/**
 * Syncs a copy of the valid fixture snapshot with $changes applied.
 *
 * @param  array<string, (callable(list<array<string, mixed>>): list<mixed>)|null>  $changes
 */
function runCatalogueSync(array $changes = [], bool $dryRun = false): SyncReport
{
    return app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make($changes)), $dryRun);
}

/**
 * Row counts of every table the catalogue sync writes.
 *
 * @return array<string, int>
 */
function catalogueTableCounts(): array
{
    return collect(['entities', 'entity_aliases', 'people', 'clubs', 'nations', 'stadiums', 'spells', 'club_stadiums'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
}

/**
 * Runs $callback and returns the SQL of every insert, update and delete it sent.
 *
 * @return list<string>
 */
function catalogueSqlWrites(Closure $callback): array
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

/**
 * Name and aliases of every live pack entity as stored, by QID.
 *
 * @return array<string, array{string, list<array{string, string}>}>
 */
function packNamesAndAliases(): array
{
    $qids = array_column(ContentPack::load(config('content.path'))->entities(), 'qid');

    return Entity::query()->whereIn('wikidata_qid', $qids)->orderBy('wikidata_qid')->get()
        ->mapWithKeys(fn (Entity $e) => [$e->wikidata_qid => [
            $e->name,
            $e->aliases()->orderBy('alias')->get()->map(fn (EntityAlias $a) => [$a->alias, $a->type->value])->all(),
        ]])->all();
}

function entityByQid(string $qid): Entity
{
    return Entity::query()->where('wikidata_qid', $qid)->firstOrFail();
}

/**
 * A person's player spells as [club QID, started_on, ended_on, started_year, ended_year, is_loan], sorted.
 *
 * @return list<array{string, ?string, ?string, ?int, ?int, bool}>
 */
function playerSpellsOf(string $qid): array
{
    return Spell::query()->where('person_id', entityByQid($qid)->id)->where('role', SpellRole::Player)->get()
        ->map(fn (Spell $s) => [
            (string) Entity::query()->findOrFail($s->team_id)->wikidata_qid,
            $s->started_on?->format('Y-m-d'), $s->ended_on?->format('Y-m-d'), $s->started_year, $s->ended_year, $s->is_loan,
        ])->sortBy(fn (array $row) => json_encode($row))->values()->all();
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  callable(array<string, mixed>): array<string, mixed>  $change
 * @return list<array<string, mixed>>
 */
function changeLine(array $lines, string $qid, callable $change): array
{
    return array_map(fn (array $line) => $line['qid'] === $qid ? $change($line) : $line, $lines);
}

it('creates the catalogue on the first run and fills the child columns of the pack entities', function () {
    syncLivePack();
    $report = runCatalogueSync();

    expect($report->count('nations', SyncReport::CREATED))->toBe(7)
        ->and($report->count('nations', SyncReport::UPDATED))->toBe(10)
        ->and($report->count('stadiums', SyncReport::CREATED))->toBe(2)
        ->and($report->count('stadiums', SyncReport::UPDATED))->toBe(10)
        ->and($report->count('clubs', SyncReport::CREATED))->toBe(4)
        ->and($report->count('clubs', SyncReport::UPDATED))->toBe(11)
        ->and($report->count('national_teams', SyncReport::CREATED))->toBe(7)
        // Q9448 gets its nation; Q18756 and Q19317 get their sitelink counts; Q324867 is not in the pack.
        ->and($report->count('competitions', SyncReport::CREATED))->toBe(1)
        ->and($report->count('competitions', SyncReport::UPDATED))->toBe(3)
        ->and($report->count('competitions', SyncReport::UNCHANGED))->toBe(0)
        ->and($report->count('people', SyncReport::CREATED))->toBe(4)
        ->and($report->count('people', SyncReport::UPDATED))->toBe(18)
        ->and($report->count('spells', SyncReport::CREATED))->toBe(45)
        ->and($report->count('club_stadiums', SyncReport::CREATED))->toBe(12)
        ->and(array_slice($report->lines(), 0, 9))->toBe([
            'nations: 7 created, 10 updated',
            'stadiums: 2 created, 10 updated',
            'clubs: 4 created, 11 updated',
            'national_teams: 7 created',
            'competitions: 1 created, 3 updated',
            'editions: 3 created',
            'people: 4 created, 18 updated',
            'spells: 45 created',
            'club_stadiums: 12 created',
        ])
        ->and(catalogueTableCounts())->toBe([
            'entities' => 82, 'entity_aliases' => 82 + 18, 'people' => 22, 'clubs' => 15, 'nations' => 17, 'stadiums' => 12,
            'spells' => 45, 'club_stadiums' => 12,
        ])
        ->and(DB::table('spells')->distinct()->orderBy('team_kind')->pluck('team_kind')->all())->toBe(['club', 'national_team']);

    $messi = Person::query()->findOrFail(entityByQid('Q615')->id);
    $barcelona = Club::query()->findOrFail(entityByQid('Q7156')->id);
    $campNou = Stadium::query()->findOrFail(entityByQid('Q159848')->id);
    $keeper = entityByQid('Q990301');

    expect($messi->born_on?->format('Y-m-d'))->toBe('1987-06-24')
        ->and($messi->nation_id)->toBe(entityByQid('Q414')->id)
        ->and($messi->position)->toBe(Position::Forward)
        ->and($barcelona->nation_id)->toBe(entityByQid('Q29')->id)
        ->and($barcelona->city)->toBe('Barcelona')
        ->and($barcelona->founded_year)->toBe(1899)
        ->and($campNou->capacity)->toBe(99354)
        ->and($campNou->opened_year)->toBe(1957)
        ->and($campNou->city)->toBe('Barcelona')
        ->and(Nation::query()->findOrFail(entityByQid('Q21')->id)->fifa_code)->toBe('ENG')
        ->and(Nation::query()->findOrFail(entityByQid('Q990001')->id)->fifa_code)->toBeNull()
        ->and(Nation::query()->findOrFail(entityByQid('Q21')->id)->confederation)->toBe(Confederation::Uefa)
        ->and(Nation::query()->findOrFail(entityByQid('Q155')->id)->confederation)->toBe(Confederation::Conmebol)
        ->and(Nation::query()->findOrFail(entityByQid('Q990001')->id)->confederation)->toBeNull()
        // A catalogue-only entity gets the snapshot name and its name alias only.
        ->and($keeper->name)->toBe('Fixture Keeper')
        ->and($keeper->kind)->toBe(EntityKind::Person)
        ->and($keeper->aliases()->get()->map(fn (EntityAlias $a) => [$a->alias, $a->type])->all())->toBe([['Fixture Keeper', AliasType::Name]])
        ->and(ClubStadium::query()->where('club_id', $barcelona->entity_id)->orderBy('from_year')->get()
            ->map(fn (ClubStadium $cs) => [Entity::query()->findOrFail($cs->stadium_id)->wikidata_qid, $cs->from_year, $cs->to_year])->all())
        ->toBe([['Q990101', 1922, 1957], ['Q159848', 1957, null]]);
});

it('reports nothing created, updated or deleted on a second run and sends no INSERT, UPDATE or DELETE', function () {
    syncLivePack();
    $dir = CatalogueFixture::make();
    app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir));
    $before = catalogueTableCounts();

    $report = null;
    $writes = catalogueSqlWrites(function () use ($dir, &$report) {
        $report = app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir));
    });

    expect($writes)->toBe([])
        ->and($report->changed())->toBeFalse()
        ->and(array_slice($report->lines(), 0, 9))->toBe([
            'nations: 17 unchanged',
            'stadiums: 12 unchanged',
            'clubs: 15 unchanged',
            'national_teams: 7 unchanged',
            'competitions: 4 unchanged',
            'editions: 3 unchanged',
            'people: 22 unchanged',
            'spells: 45 unchanged',
            'club_stadiums: 12 unchanged',
        ])
        ->and(catalogueTableCounts())->toBe($before);
});

it('keeps the name and aliases of all 54 pack entities when the snapshot labels them differently', function () {
    syncLivePack();
    $before = packNamesAndAliases();
    $relabel = fn (array $lines) => array_map(fn (array $line) => [...$line, 'name' => 'Wikidata '.$line['name']], $lines);

    runCatalogueSync(['nations' => $relabel, 'stadiums' => $relabel, 'clubs' => $relabel, 'people' => $relabel, 'competitions' => $relabel]);

    expect($before)->toHaveCount(54)
        ->and(packNamesAndAliases())->toBe($before)
        ->and(entityByQid('Q8682')->name)->toBe('Real Madrid')
        ->and(Club::query()->findOrFail(entityByQid('Q8682')->id)->founded_year)->toBe(1902)
        // Catalogue-only entities take the snapshot label.
        ->and(entityByQid('Q990201')->name)->toBe('Wikidata Fixture Juventus');
});

it('creates a pack entity that is not stored yet with its pack name, never the snapshot label', function () {
    runCatalogueSync();

    expect(entityByQid('Q8682')->name)->toBe('Real Madrid')
        ->and(entityByQid('Q8682')->aliases()->pluck('alias')->all())->toBe(['Real Madrid'])
        ->and(entityByQid('Q1130849')->name)->toBe('Liverpool');
});

it('renames a catalogue-only entity and moves its name alias, other aliases untouched', function () {
    runCatalogueSync();
    $keeper = entityByQid('Q990301');
    EntityAlias::query()->create(['entity_id' => $keeper->id, 'alias' => 'The Wall', 'alias_norm' => 'the wall', 'type' => AliasType::Nickname]);
    EntityAlias::query()->create(['entity_id' => $keeper->id, 'alias' => 'Keeper Junior', 'alias_norm' => 'keeper junior', 'type' => AliasType::Spelling]);

    $report = runCatalogueSync(['people' => fn (array $lines) => changeLine($lines, 'Q990301', fn (array $l) => [...$l, 'name' => 'Keeper Junior'])]);

    $keeper->refresh();
    expect($report->count('people', SyncReport::UPDATED))->toBe(1)
        ->and($keeper->name)->toBe('Keeper Junior')
        ->and($keeper->aliases()->orderBy('alias')->get()->map(fn (EntityAlias $a) => [$a->alias, $a->type->value])->all())
        ->toBe([['Keeper Junior', 'name'], ['The Wall', 'nickname']]);
});

it('stores born_on, started_on and ended_on only at day precision and the years whenever there is a year', function () {
    runCatalogueSync();

    expect(Person::query()->findOrFail(entityByQid('Q990301')->id)->born_on)->toBeNull()
        ->and(Person::query()->findOrFail(entityByQid('Q990302')->id)->born_on)->toBeNull()
        ->and(playerSpellsOf('Q990301'))->toBe([
            ['Q990202', null, null, 2011, 2011, false],
            ['Q990204', null, null, 2008, 2010, true],
            ['Q990204', null, null, 2008, 2010, true],
            ['Q990204', null, null, null, null, false],
        ])
        ->and(playerSpellsOf('Q969725'))->toBe([
            ['Q15789', '2023-08-12', null, 2023, null, false],
            ['Q990202', null, '2023-08-12', 2009, 2023, false],
        ]);
});

it('replaces the player spells of a snapshot person, leaving coach spells and absent people alone', function () {
    runCatalogueSync();
    $messi = entityByQid('Q615');
    $coach = Spell::query()->create(['person_id' => $messi->id, 'team_id' => entityByQid('Q7156')->id, 'team_kind' => EntityKind::Club, 'role' => SpellRole::Coach, 'started_on' => '2030-07-01']);
    $absent = app(EntityWriter::class)->syncCatalogue(EntityKind::Person, 'Q990999', 'Absent Player', [], false);
    $absentSpell = Spell::query()->create(['person_id' => $absent->id, 'team_id' => entityByQid('Q9616')->id, 'team_kind' => EntityKind::Club, 'role' => SpellRole::Player, 'started_year' => 2001]);

    $report = runCatalogueSync(['people' => fn (array $lines) => changeLine($lines, 'Q615', fn (array $l) => [...$l, 'spells' => [
        ['team' => 'Q7156', 'start' => '2004-10-16', 'end' => '2021-08-05', 'loan' => false, 'league_apps' => null, 'league_goals' => null, 'ref' => 'Q615$fixture-spell-1', 'retrieved' => '2026-12-01'],
        ['team' => 'Q483020', 'start' => '2021-08-10', 'end' => '2023-07-01', 'loan' => false, 'league_apps' => null, 'league_goals' => null, 'ref' => 'Q615$fixture-spell-2', 'retrieved' => '2026-12-01'],
    ]])]);

    expect($report->count('spells', SyncReport::CREATED))->toBe(1)
        ->and($report->count('spells', SyncReport::DELETED))->toBe(1)
        ->and($report->count('spells', SyncReport::UNCHANGED))->toBe(44)
        ->and($report->count('people', SyncReport::UNCHANGED))->toBe(22)
        ->and(playerSpellsOf('Q615'))->toBe([
            ['Q483020', '2021-08-10', '2023-07-01', 2021, 2023, false],
            ['Q7156', '2004-10-16', '2021-08-05', 2004, 2021, false],
        ])
        ->and($coach->fresh())->not->toBeNull()
        ->and($absentSpell->fresh())->not->toBeNull()
        ->and($absent->fresh())->not->toBeNull();
});

it('replaces the home stadiums of a snapshot club', function () {
    runCatalogueSync();

    $report = runCatalogueSync(['clubs' => fn (array $lines) => changeLine($lines, 'Q9617', fn (array $l) => [...$l, 'stadiums' => [
        ['stadium' => 'Q990102', 'from_year' => 1913, 'to_year' => 2006],
        ['stadium' => 'Q163995', 'from_year' => 2006, 'to_year' => null],
    ]])]);

    expect($report->count('club_stadiums', SyncReport::CREATED))->toBe(1)
        ->and($report->count('club_stadiums', SyncReport::DELETED))->toBe(1)
        ->and($report->count('club_stadiums', SyncReport::UNCHANGED))->toBe(11)
        ->and(ClubStadium::query()->where('club_id', entityByQid('Q9617')->id)->orderBy('to_year')->get()
            ->map(fn (ClubStadium $cs) => [Entity::query()->findOrFail($cs->stadium_id)->wikidata_qid, $cs->from_year, $cs->to_year])->all())
        ->toBe([['Q163995', 2006, null], ['Q990102', 1913, 2006]]);
});

it('never deletes an entity that left the snapshot, nor its spells', function () {
    runCatalogueSync();
    $before = catalogueTableCounts();

    $report = runCatalogueSync([
        'people' => fn (array $lines) => array_values(array_filter($lines, fn (array $l) => $l['qid'] !== 'Q990301')),
        'clubs' => fn (array $lines) => array_values(array_filter($lines, fn (array $l) => $l['qid'] !== 'Q990204')),
    ]);

    expect($report->changed())->toBeFalse()
        ->and(catalogueTableCounts())->toBe($before)
        ->and(playerSpellsOf('Q990301'))->toHaveCount(4)
        ->and(entityByQid('Q990204')->name)->toBe('Fixture Wanderers');
});

it('never sets fee_eur', function () {
    runCatalogueSync();

    expect(Spell::query()->count())->toBe(45)
        ->and(Spell::query()->whereNotNull('fee_eur')->count())->toBe(0);
});

it('never adopts a stored entity without a QID by its name', function () {
    $prototype = app(EntityWriter::class)->create(EntityKind::Club, 'Fixture Juventus');

    runCatalogueSync();

    expect($prototype->fresh()?->wikidata_qid)->toBeNull()
        ->and(Entity::query()->where('kind', EntityKind::Club)->where('name', 'Fixture Juventus')->count())->toBe(2);
});

it('moves a fifa_code from one nation to another, also from a nation that left the snapshot', function () {
    runCatalogueSync();
    $swap = fn (array $lines) => array_map(fn (array $l) => match ($l['qid']) {
        'Q20' => [...$l, 'fifa_code' => 'SWE'],
        'Q34' => [...$l, 'fifa_code' => 'NOR'],
        'Q990001' => [...$l, 'fifa_code' => 'ARG'],
        default => $l,
    }, array_values(array_filter($lines, fn (array $l) => $l['qid'] !== 'Q414')));
    // Argentina left the snapshot; its people and its national team point at Fixture Land instead.
    $people = fn (array $lines) => array_map(fn (array $l) => $l['nation'] === 'Q414' ? [...$l, 'nation' => 'Q990001'] : $l, $lines);

    $report = runCatalogueSync(['nations' => $swap, 'people' => $people, 'national_teams' => $people]);

    $code = fn (string $qid) => Nation::query()->findOrFail(entityByQid($qid)->id)->fifa_code;
    // Q20, Q34 and Q990001 take a code; Q414, no longer in the snapshot, loses ARG and counts as updated too.
    expect($report->count('nations', SyncReport::UPDATED))->toBe(4)
        ->and($report->count('nations', SyncReport::UNCHANGED))->toBe(13)
        ->and($code('Q20'))->toBe('SWE')
        ->and($code('Q34'))->toBe('NOR')
        ->and($code('Q990001'))->toBe('ARG')
        ->and($code('Q414'))->toBeNull();
});

it('counts a nation whose fifa_code moved to another nation as updated once, also when the snapshot now gives it none', function () {
    runCatalogueSync();

    $report = runCatalogueSync(['nations' => fn (array $lines) => array_map(fn (array $l) => match ($l['qid']) {
        'Q20' => [...$l, 'fifa_code' => 'SWE'],
        'Q34' => [...$l, 'fifa_code' => null],
        default => $l,
    }, $lines)]);

    expect($report->count('nations', SyncReport::UPDATED))->toBe(2)
        ->and($report->count('nations', SyncReport::UNCHANGED))->toBe(15)
        ->and(Nation::query()->findOrFail(entityByQid('Q20')->id)->fifa_code)->toBe('SWE')
        ->and(Nation::query()->findOrFail(entityByQid('Q34')->id)->fifa_code)->toBeNull();
});

it('writes nations.confederation, updates it when the snapshot changes it and leaves it alone on a second run', function () {
    runCatalogueSync();
    $confederation = fn (string $qid) => Nation::query()->findOrFail(entityByQid($qid)->id)->confederation;
    $change = fn (array $lines) => array_map(fn (array $l) => match ($l['qid']) {
        'Q990001' => [...$l, 'confederation' => 'OFC'],
        'Q884' => [...$l, 'confederation' => null],
        default => $l,
    }, $lines);

    $report = runCatalogueSync(['nations' => $change]);
    $again = runCatalogueSync(['nations' => $change]);

    expect($report->count('nations', SyncReport::UPDATED))->toBe(2)
        ->and($report->count('nations', SyncReport::UNCHANGED))->toBe(15)
        ->and($confederation('Q990001'))->toBe(Confederation::Ofc)
        ->and($confederation('Q884'))->toBeNull()
        ->and($confederation('Q79'))->toBe(Confederation::Caf)
        ->and(DB::table('nations')->where('entity_id', entityByQid('Q990001')->id)->value('confederation'))->toBe('OFC')
        ->and($again->changed())->toBeFalse();
});

it('refuses a confederation that is not one of the six', function (mixed $value, string $shown) {
    $dir = CatalogueFixture::make(['nations' => fn (array $lines) => changeLine($lines, 'Q21', fn (array $l) => [...$l, 'confederation' => $value])]);

    expect(CatalogueSnapshot::load($dir)->errors())
        ->toBe(["nations.jsonl line 2 (Q21): confederation must be UEFA, CONMEBOL, CONCACAF, CAF, AFC, OFC or null, got {$shown}"]);
})->with([
    'FIFA' => ['FIFA', '"FIFA"'],
    'lower case' => ['uefa', '"uefa"'],
    'a QID' => ['Q35572', '"Q35572"'],
    'a number' => [1, '1'],
]);

it('refuses a nations line without the confederation key', function () {
    $dir = CatalogueFixture::make(['nations' => fn (array $lines) => changeLine($lines, 'Q21', fn (array $l) => array_diff_key($l, ['confederation' => true]))]);

    expect(CatalogueSnapshot::load($dir)->errors())
        ->toBe(['nations.jsonl line 2 (Q21): keys must be exactly qid, name, fifa_code, confederation, sitelinks in this order']);
});

it('creates the missing child row of a stored entity instead of failing the sync', function () {
    // Q990301 stored without its people row (written by hand, or before EntityWriter existed).
    $id = DB::table('entities')->insertGetId(['kind' => EntityKind::Person->value, 'name' => 'Fixture Keeper', 'wikidata_qid' => 'Q990301', 'created_at' => now(), 'updated_at' => now()]);

    $report = runCatalogueSync();

    $keeper = Person::query()->findOrFail($id);
    expect($report->count('people', SyncReport::CREATED))->toBe(21)
        ->and($report->count('people', SyncReport::UPDATED))->toBe(1)
        ->and($keeper->position)->toBe(Position::Goalkeeper)
        ->and($keeper->nation_id)->toBe(entityByQid('Q990001')->id)
        ->and(playerSpellsOf('Q990301'))->toHaveCount(4);
});

it('refuses a name with no letter or digit left after TextNormalizer::norm()', function () {
    runCatalogueSync();
    $dir = CatalogueFixture::make(['people' => fn (array $lines) => changeLine($lines, 'Q990301', fn (array $l) => [...$l, 'name' => '!!!'])]);

    $snapshot = CatalogueSnapshot::load($dir);

    expect($snapshot->errors())->toBe(['people.jsonl line 17 (Q990301): name "!!!" has no letter or digit left after TextNormalizer::norm()']);
    expect(fn () => app(CatalogueSync::class)->run($snapshot))->toThrow(InvalidArgumentException::class, 'name "!!!" has no letter or digit');
    expect(entityByQid('Q990301')->name)->toBe('Fixture Keeper')
        ->and(entityByQid('Q990301')->aliases()->pluck('alias')->all())->toBe(['Fixture Keeper']);
});

it('refuses a name whose TextNormalizer::norm() is longer than entity_aliases.alias_norm', function () {
    runCatalogueSync();
    // 76 and 75 characters; norm() turns every ß into ss: 152 and 150 characters.
    $long = str_repeat('ß', 76);
    $dir = CatalogueFixture::make([
        'people' => fn (array $lines) => changeLine($lines, 'Q990301', fn (array $l) => [...$l, 'name' => $long]),
        'clubs' => fn (array $lines) => changeLine($lines, 'Q990204', fn (array $l) => [...$l, 'name' => str_repeat('ß', 75)]),
    ]);

    $snapshot = CatalogueSnapshot::load($dir);

    expect($snapshot->errors())->toBe(["people.jsonl line 17 (Q990301): name \"$long\" is 152 characters long after TextNormalizer::norm(), more than 150"]);
    expect(fn () => app(CatalogueSync::class)->run($snapshot))->toThrow(InvalidArgumentException::class, 'is 152 characters long after TextNormalizer::norm()');
    expect(entityByQid('Q990301')->name)->toBe('Fixture Keeper')
        ->and(entityByQid('Q990301')->aliases()->pluck('alias')->all())->toBe(['Fixture Keeper'])
        ->and(entityByQid('Q990204')->name)->toBe('Fixture Wanderers');
});

it('catalogue:sync checks the snapshot against the database once', function () {
    $dir = CatalogueFixture::make();
    $once = CatalogueFixture::kindLookups(fn () => CatalogueSnapshot::load($dir)->checkDatabase());

    $sync = CatalogueFixture::kindLookups(fn () => $this->artisan('catalogue:sync', ['--path' => $dir])->assertSuccessful()->run());
    $dryRun = CatalogueFixture::kindLookups(fn () => $this->artisan('catalogue:sync', ['--path' => $dir, '--dry-run' => true])->assertSuccessful()->run());

    // Seven entity files with lines (nations to people, editions included) and the content pack.
    expect($once)->toBe(8)
        ->and($sync)->toBe($once)
        ->and($dryRun)->toBe($once);
});

it('CatalogueSync::run() checks an unchecked snapshot against the database itself', function () {
    $dir = CatalogueFixture::make();
    $once = CatalogueFixture::kindLookups(fn () => CatalogueSnapshot::load($dir)->checkDatabase());

    expect(CatalogueFixture::kindLookups(fn () => app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir), true)))->toBe($once);
});

it('lists every snapshot error at once and writes nothing', function () {
    $dir = CatalogueFixture::make([
        'nations' => fn (array $lines) => [
            ...changeLine($lines, 'Q31', fn (array $l) => [...$l, 'fifa_code' => 'ENG']),
            ['qid' => 'Q990002', 'name' => 'Bad Code', 'fifa_code' => 'xx', 'confederation' => 'FIFA', 'sitelinks' => 40],
        ],
        'stadiums' => fn (array $lines) => changeLine(changeLine($lines, 'Q990102', fn (array $l) => [...$l, 'capacity' => -1, 'city' => str_repeat('c', 101)]),
            'Q45671', fn (array $l) => [...$l, 'nation' => 'Q1']),
        'clubs' => fn (array $lines) => changeLine(changeLine($lines, 'Q990204', fn (array $l) => [...$l, 'founded_year' => 40000, 'stadiums' => [['stadium' => 'Q2', 'from_year' => null, 'to_year' => null]]]),
            'Q990203', fn (array $l) => ['name' => $l['name'], ...$l]),
        'people' => fn (array $lines) => [
            ...changeLine(changeLine($lines, 'Q990302', fn (array $l) => [...$l, 'born' => '1990-13-01', 'position' => 'striker', 'name' => '']),
                'Q990301', fn (array $l) => [...$l, 'spells' => [['team' => 'Q3', 'start' => '2008/1', 'end' => null, 'loan' => 'yes', 'league_apps' => null, 'league_goals' => null, 'ref' => 'x', 'retrieved' => '2026-12-01']], 'name' => str_repeat('n', 151)]),
            ['qid' => 'Q7156', 'name' => 'Duplicate', 'born' => null, 'nation' => null, 'position' => null, 'spells' => [], 'sitelinks' => 40],
            ['qid' => 'Q5', 'name' => 'Unsorted', 'born' => null, 'nation' => null, 'position' => null, 'spells' => [], 'sitelinks' => 40],
        ],
    ]);
    file_put_contents("$dir/people.jsonl", "{not json\n", FILE_APPEND);
    file_put_contents("$dir/stadiums.jsonl", '{"qid":"Q990103","name":"No Newline","nation":null,"city":null,"capacity":null,"opened_year":null,"sitelinks":40}', FILE_APPEND);

    $snapshot = CatalogueSnapshot::load($dir);

    expect($snapshot->errors())->toBe([
        'nations.jsonl line 4 (Q31): fifa_code "ENG" is also the fifa_code of Q21',
        'nations.jsonl line 18 (Q990002): fifa_code must be 3 letters A to Z or null, got "xx"',
        'nations.jsonl line 18 (Q990002): confederation must be UEFA, CONMEBOL, CONCACAF, CAF, AFC, OFC or null, got "FIFA"',
        'stadiums.jsonl line 1 (Q45671): unknown nation "Q1"',
        'stadiums.jsonl line 12 (Q990102): city must be text of 1 to 100 characters or null',
        'stadiums.jsonl line 12 (Q990102): capacity must be a whole number from 0 to 4294967295 or null, got -1',
        'stadiums.jsonl: the last line does not end in a newline',
        'clubs.jsonl line 13 (Q990203): keys must be exactly qid, name, nation, city, founded_year, stadiums, sitelinks in this order',
        'clubs.jsonl line 14 (Q990204): founded_year must be a whole number from -32768 to 32767 or null, got 40000',
        'clubs.jsonl line 14 (Q990204): stadium 1 has unknown stadium "Q2"',
        'people.jsonl line 17 (Q990301): name must be text of 1 to 150 characters',
        'people.jsonl line 17 (Q990301): spell 1 has unknown team "Q3"',
        'people.jsonl line 17 (Q990301): spell 1 start must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got "2008/1"',
        'people.jsonl line 17 (Q990301): spell 1 loan must be true or false',
        'people.jsonl line 18 (Q990302): name must be text of 1 to 150 characters',
        'people.jsonl line 18 (Q990302): born must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got "1990-13-01"',
        'people.jsonl line 18 (Q990302): position must be goalkeeper, defender, midfielder, forward or null, got "striker"',
        'people.jsonl line 23 (Q7156): "Q7156" is not sorted by its number (after "Q66606355")',
        'people.jsonl line 23 (Q7156): "Q7156" is also in clubs.jsonl',
        'people.jsonl line 24 (Q5): "Q5" is not sorted by its number (after "Q7156")',
        'people.jsonl line 25: not valid JSON (Syntax error)',
    ]);

    expect(fn () => app(CatalogueSync::class)->run($snapshot))->toThrow(InvalidArgumentException::class, 'unknown team "Q3"');
    $this->artisan('catalogue:sync', ['--path' => $dir])
        // checkDatabase() adds one: Q7156 is a club in the content pack.
        ->expectsOutputToContain('The catalogue snapshot in '.$dir.' has 22 error(s); nothing was written:')
        ->expectsOutputToContain('people.jsonl: "Q7156" is a club in the content pack (entities.json), not a person')
        ->expectsOutputToContain('people.jsonl line 17 (Q990301): spell 1 has unknown team "Q3"')
        ->expectsOutputToContain('people.jsonl line 25: not valid JSON (Syntax error)')
        ->assertFailed();
    expect(catalogueTableCounts()['entities'])->toBe(0);
});

it('reports a missing file, an empty line and a line that is not an object', function () {
    // Every other file of the empty snapshot is there, so nothing else refers to the missing ones.
    $dir = CatalogueFixture::make(['stadiums' => null], ['nations.jsonl' => "[1]\n\n"], '../empty');

    expect(CatalogueSnapshot::load($dir)->errors())->toBe([
        'nations.jsonl line 1: not a JSON object',
        'nations.jsonl line 2: empty line',
        'stadiums.jsonl: missing',
    ]);
});

it('refuses a QID stored with another kind or listed with another kind in the content pack', function () {
    syncLivePack();
    app(EntityWriter::class)->syncCatalogue(EntityKind::Stadium, 'Q990302', 'Not A Person', [], false);
    // Q7156 (Barcelona) is a club in entities.json and stored as one; this snapshot has it in people.jsonl.
    $dir = CatalogueFixture::make([
        'clubs' => fn (array $lines) => array_values(array_filter($lines, fn (array $l) => $l['qid'] !== 'Q7156')),
        'team_names' => fn (array $lines) => array_values(array_filter($lines, fn (array $l) => $l['team'] !== 'Q7156')),
        'people' => function (array $lines) {
            $lines = array_map(fn (array $l) => [...$l, 'spells' => array_values(array_filter($l['spells'], fn (array $s) => $s['team'] !== 'Q7156'))], $lines);
            $lines[] = ['qid' => 'Q7156', 'name' => 'FC Barcelona', 'born' => null, 'nation' => null, 'position' => null, 'spells' => [], 'sitelinks' => 40];
            usort($lines, fn (array $a, array $b) => (int) mb_substr($a['qid'], 1) <=> (int) mb_substr($b['qid'], 1));

            return $lines;
        },
    ]);
    $errors = [
        'people.jsonl: "Q7156" is a club in the database, not a person',
        'people.jsonl: "Q7156" is a club in the content pack (entities.json), not a person',
        'people.jsonl: "Q990302" is a stadium in the database, not a person',
    ];

    $snapshot = CatalogueSnapshot::load($dir);
    expect($snapshot->errors())->toBe([]);
    $snapshot->checkDatabase();
    expect($snapshot->errors())->toBe($errors);

    $before = catalogueTableCounts();
    expect(fn () => app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir)))->toThrow(InvalidArgumentException::class, $errors[2]);
    $this->artisan('catalogue:sync', ['--path' => $dir])->expectsOutputToContain($errors[0])->assertFailed();
    $this->artisan('catalogue:sync', ['--path' => $dir, '--dry-run' => true])->expectsOutputToContain($errors[1])->assertFailed();
    expect(catalogueTableCounts())->toBe($before);
});

it('refuses to sync while the content pack has errors', function () {
    config(['content.path' => ContentPackFixture::DIR.'/broken']);

    $this->artisan('catalogue:sync', ['--path' => CatalogueFixture::make()])
        ->expectsOutputToContain('content pack: quickfire.json: duplicate key "fixture-question-one"')
        ->assertFailed();
    expect(catalogueTableCounts()['entities'])->toBe(0);
});

it('catalogue:sync --dry-run reports what it would do and writes nothing', function () {
    syncLivePack();
    $before = catalogueTableCounts();

    $this->artisan('catalogue:sync', ['--dry-run' => true, '--path' => CatalogueFixture::make()])
        ->expectsOutputToContain('Dry run: nothing was written. The sync would do:')
        ->expectsOutputToContain('people: 4 created, 18 updated')
        ->expectsOutputToContain('spells: 45 created')
        ->assertSuccessful();

    expect(catalogueTableCounts())->toBe($before)
        ->and(Person::query()->whereNotNull('position')->count())->toBe(0);
});

it('catalogue:sync syncs the configured snapshot by default, --path another one', function () {
    config(['content.catalogue_path' => CatalogueFixture::make()]);

    $this->artisan('catalogue:sync')
        ->expectsOutputToContain('Catalogue synced from '.config('content.catalogue_path').':')
        ->expectsOutputToContain('nations: 17 created')
        ->assertSuccessful();
    $this->artisan('catalogue:sync', ['--path' => CatalogueFixture::DIR.'/../empty'])
        ->expectsOutputToContain('people: nothing')
        ->assertSuccessful();

    expect(catalogueTableCounts()['entities'])->toBe(80);
});

it('casts people.position to the Position enum', function () {
    runCatalogueSync();

    expect(Person::query()->findOrFail(entityByQid('Q68060')->id)->position)->toBe(Position::Goalkeeper)
        ->and(Person::query()->findOrFail(entityByQid('Q133903')->id)->position)->toBe(Position::Defender)
        ->and(Person::query()->findOrFail(entityByQid('Q990302')->id)->position)->toBeNull()
        ->and(array_map(fn (Position $p) => $p->value, Position::cases()))->toBe(['goalkeeper', 'defender', 'midfielder', 'forward']);
});

// entities.sitelinks: the Wikidata sitelink count of a snapshot entity line, the popularity of the entity.

/** The stored sitelink count of the entity with this QID. */
function sitelinksOf(string $qid): ?int
{
    return entityByQid($qid)->sitelinks;
}

/**
 * A change of one fixture file that gives these entities these counts.
 *
 * @param  array<string, int>  $counts  by QID
 */
function withSitelinks(array $counts): Closure
{
    return fn (array $lines) => array_map(fn (array $l) => isset($counts[$l['qid']]) ? [...$l, 'sitelinks' => $counts[$l['qid']]] : $l, $lines);
}

it('refuses a sitelinks value that is not a whole number from 0 to 65535', function (mixed $value, string $shown) {
    $dir = CatalogueFixture::make(['people' => fn (array $lines) => changeLine($lines, 'Q990301', fn (array $l) => [...$l, 'sitelinks' => $value])]);

    expect(CatalogueSnapshot::load($dir)->errors())
        ->toBe(["people.jsonl line 17 (Q990301): sitelinks must be a whole number from 0 to 65535, got {$shown}"]);
})->with([
    'null' => [null, 'null'],
    'negative' => [-1, '-1'],
    'a string' => ['40', '"40"'],
    'a fraction' => [1.5, '1.5'],
    'above the column' => [65536, '65536'],
]);

it('checks the sitelinks of every entity file', function (string $file) {
    $qid = CatalogueFixture::lines($file)[0]['qid'];
    $dir = CatalogueFixture::make([$file => fn (array $lines) => changeLine($lines, $qid, fn (array $l) => [...$l, 'sitelinks' => -1])]);

    expect(CatalogueSnapshot::load($dir)->errors())
        ->toBe(["{$file}.jsonl line 1 ({$qid}): sitelinks must be a whole number from 0 to 65535, got -1"]);
})->with(['nations', 'stadiums', 'clubs', 'national_teams', 'competitions', 'editions', 'people']);

it('accepts the smallest and the largest sitelinks count', function () {
    runCatalogueSync(['people' => withSitelinks(['Q615' => 65535, 'Q990301' => 0])]);

    expect(sitelinksOf('Q615'))->toBe(65535)
        ->and(sitelinksOf('Q990301'))->toBe(0);
});

it('writes entities.sitelinks for every kind, for catalogue and for pack entities', function () {
    syncLivePack();
    expect(Entity::query()->whereNotNull('sitelinks')->count())->toBe(0);

    runCatalogueSync([
        'nations' => withSitelinks(['Q29' => 301]),
        'stadiums' => withSitelinks(['Q159848' => 91]),
        'clubs' => withSitelinks(['Q7156' => 151, 'Q990204' => 3]),
        'national_teams' => withSitelinks(['Q79800' => 121]),
        'competitions' => withSitelinks(['Q19317' => 181]),
        'editions' => withSitelinks(['Q284163' => 101]),
        'people' => withSitelinks(['Q615' => 201, 'Q990301' => 7]),
    ]);

    expect(array_map(sitelinksOf(...), ['Q29', 'Q159848', 'Q7156', 'Q990204', 'Q79800', 'Q19317', 'Q284163', 'Q615', 'Q990301', 'Q8682']))
        ->toBe([301, 91, 151, 3, 121, 181, 101, 201, 7, 40])
        // Only an entity no snapshot line gives has none: the two pack competitions the fixture snapshot lacks.
        ->and(Entity::query()->whereNull('sitelinks')->count())->toBe(2);

    // The content pack gives no count: its sync leaves the stored one.
    syncLivePack();

    expect(sitelinksOf('Q615'))->toBe(201)
        ->and(sitelinksOf('Q8682'))->toBe(40);
});

it('gives a stored edition without a QID that it adopts by name the sitelinks of its line', function () {
    syncLivePack();
    $edition = app(EntityWriter::class)->create(EntityKind::Edition, '2022 FIFA World Cup', ['competition_id' => entityByQid('Q19317')->id, 'season' => '2022']);

    runCatalogueSync(['editions' => withSitelinks(['Q284163' => 77])]);

    expect($edition->fresh()?->wikidata_qid)->toBe('Q284163')
        ->and($edition->fresh()?->sitelinks)->toBe(77);
});

it('updates only the entity whose sitelinks changed, and writes nothing on the run after it', function () {
    syncLivePack();
    runCatalogueSync();
    $dir = CatalogueFixture::make(['people' => withSitelinks(['Q615' => 41])]);

    $report = null;
    $writes = catalogueSqlWrites(function () use ($dir, &$report) {
        $report = app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir));
    });

    expect(array_slice($report->lines(), 0, 9))->toBe([
        'nations: 17 unchanged',
        'stadiums: 12 unchanged',
        'clubs: 15 unchanged',
        'national_teams: 7 unchanged',
        'competitions: 4 unchanged',
        'editions: 3 unchanged',
        'people: 1 updated, 21 unchanged',
        'spells: 45 unchanged',
        'club_stadiums: 12 unchanged',
    ])
        // Besides the fingerprint of the changed snapshot: one UPDATE, of the one entity.
        ->and(array_values(array_filter($writes, fn (string $sql) => ! str_contains($sql, 'catalogue_fingerprints'))))->toHaveCount(1)
        ->and(sitelinksOf('Q615'))->toBe(41);

    expect(catalogueSqlWrites(fn () => app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir))))->toBe([]);
});

it('syncByQid() and syncCatalogue() write a given sitelinks count and keep the stored one without it', function () {
    $writer = app(EntityWriter::class);

    $byQid = $writer->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', [], [], 12);
    $new = $writer->syncCatalogue(EntityKind::Club, 'Q990999', 'New Club', [], false, 13);
    $without = $writer->syncCatalogue(EntityKind::Club, 'Q990998', 'Countless Club', [], false);

    expect([$byQid->fresh()?->sitelinks, $new->fresh()?->sitelinks, $without->fresh()?->sitelinks])->toBe([12, 13, null]);

    $writer->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', []);
    $writer->syncCatalogue(EntityKind::Club, 'Q990999', 'New Club', [], false);

    expect([$byQid->fresh()?->sitelinks, $new->fresh()?->sitelinks])->toBe([12, 13]);

    $writer->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', [], [], 14);
    // keepName protects the name and aliases only: the count is written.
    $writer->syncCatalogue(EntityKind::Club, 'Q990999', 'Another Name', [], true, 15);

    expect([$byQid->fresh()?->sitelinks, $new->fresh()?->sitelinks, $new->fresh()?->name])->toBe([14, 15, 'New Club']);
});
