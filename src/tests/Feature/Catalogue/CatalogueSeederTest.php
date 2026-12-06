<?php

use App\Catalogue\CatalogueSnapshot;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\Spell;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// The live pack's hand-written files: no test here reads a generated item, and each sync would load them.
beforeEach(function () {
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);
});

afterEach(function () {
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

it('runs from tests with the empty fixture snapshot, never the committed one', function () {
    expect(config('content.catalogue_path'))->toBe(base_path('tests/Fixtures/catalogue/empty'));
});

it('db:seed syncs the content pack, then the catalogue snapshot, and a second seed skips the unchanged snapshot', function () {
    config(['content.catalogue_path' => CatalogueFixture::make()]);

    $this->seed();

    // One entity per QID of the live pack's entities.json and of the fixture snapshot's seven entity files (the fixture
    // snapshot alone has 80, see "CatalogueSeeder checks the snapshot against the database once"), counted from the files.
    $entities = CatalogueFixture::countsWithPack(config('content.path'))['entities'];

    expect(Entity::query()->count())->toBe($entities)
        ->and(Entity::query()->where('wikidata_qid', 'Q8682')->value('name'))->toBe('Real Madrid')
        ->and(Spell::query()->count())->toBe(45)
        ->and(Puzzle::query()->count())->toBeGreaterThan(0);

    $this->artisan('db:seed', ['--force' => true])
        ->expectsOutputToContain('Catalogue snapshot unchanged since the last sync')
        ->assertSuccessful();
    expect(Entity::query()->count())->toBe($entities);

    // The same sync, forced, finds everything in line.
    $this->artisan('catalogue:sync', ['--force' => true])
        ->expectsOutputToContain('people: 22 unchanged')
        ->expectsOutputToContain('spells: 45 unchanged')
        ->expectsOutputToContain('matches: 11 unchanged')
        ->assertSuccessful();
    expect(Entity::query()->count())->toBe($entities);
});

it('db:seed fails on a content pack error before the catalogue writes anything', function () {
    config(['content.path' => ContentPackFixture::DIR.'/broken', 'content.catalogue_path' => CatalogueFixture::make()]);

    $this->artisan('db:seed', ['--force' => true])
        ->expectsOutputToContain('quickfire.json: duplicate key "fixture-question-one"')
        ->assertFailed();

    expect(DB::table('entities')->count())->toBe(0)
        ->and(DB::table('spells')->count())->toBe(0)
        ->and(DB::table('club_stadiums')->count())->toBe(0);
});

it('CatalogueSeeder checks the snapshot against the database once', function () {
    $dir = CatalogueFixture::make();
    config(['content.catalogue_path' => $dir]);
    $once = CatalogueFixture::kindLookups(fn () => CatalogueSnapshot::load($dir)->checkDatabase());

    $seed = CatalogueFixture::kindLookups(fn () => $this->seed(CatalogueSeeder::class));

    expect($once)->toBe(8)
        ->and($seed)->toBe($once)
        ->and(Entity::query()->count())->toBe(80);
});

it('CatalogueSeeder prints every snapshot error and writes nothing', function () {
    $dir = CatalogueFixture::make(['people' => fn (array $lines) => array_map(
        fn (array $l) => $l['qid'] === 'Q990302' ? [...$l, 'born' => '1990-02-30'] : $l,
        $lines,
    )]);
    config(['content.catalogue_path' => $dir]);

    // db:seed prints the message in one error box, wrapped at the terminal width.
    $exit = Artisan::call('db:seed', ['--class' => CatalogueSeeder::class, '--force' => true]);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

    expect($exit)->toBe(1)
        ->and($output)->toContain('The catalogue snapshot in '.$dir.' has 1 error(s); nothing was written: people.jsonl line 18 (Q990302): born must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got "1990-02-30"');
    expect(DB::table('entities')->count())->toBe(0);
});
