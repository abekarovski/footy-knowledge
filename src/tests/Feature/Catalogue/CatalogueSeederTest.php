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

afterEach(function () {
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

it('runs from tests with the empty fixture snapshot, never the committed one', function () {
    expect(config('content.catalogue_path'))->toBe(base_path('tests/Fixtures/catalogue/empty'));
});

it('db:seed syncs the content pack, then the catalogue snapshot, and a second seed changes nothing', function () {
    config(['content.catalogue_path' => CatalogueFixture::make()]);

    $this->seed();

    // The 64 entities of the fixture snapshot and the five competitions of the content pack.
    expect(Entity::query()->count())->toBe(69)
        ->and(Entity::query()->where('wikidata_qid', 'Q8682')->value('name'))->toBe('Real Madrid')
        ->and(Spell::query()->count())->toBe(40)
        ->and(Puzzle::query()->count())->toBeGreaterThan(0);

    $this->artisan('db:seed', ['--force' => true])
        ->expectsOutputToContain('people: 20 unchanged')
        ->expectsOutputToContain('spells: 40 unchanged')
        ->assertSuccessful();
    expect(Entity::query()->count())->toBe(69);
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

    expect($once)->toBe(5)
        ->and($seed)->toBe($once)
        ->and(Entity::query()->count())->toBe(64);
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
        ->and($output)->toContain('The catalogue snapshot in '.$dir.' has 1 error(s); nothing was written: people.jsonl line 17 (Q990302): born must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got "1990-02-30"');
    expect(DB::table('entities')->count())->toBe(0);
});
