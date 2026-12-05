<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync;
use App\Catalogue\EntityWriter;
use App\Catalogue\SyncFingerprint;
use App\Content\SyncReport;
use App\Models\CatalogueFingerprint;
use App\Models\Entity;
use App\Models\Person;
use App\Models\Spell;
use App\Scopes\ScopeResolver;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// A catalogue sync whose fingerprint (snapshot files, content pack entities.json, sync code) is the one the last real
// sync recorded is skipped, by catalogue:sync and by CatalogueSeeder (db:seed). --force syncs anyway, --dry-run never
// skips and never records.

// The live pack's hand-written files: no test here reads a generated item, and each sync would load them.
beforeEach(function () {
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);
});

afterEach(function () {
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

/** @return list<string> */
function recordedFingerprints(): array
{
    return CatalogueFingerprint::query()->orderBy('id')->pluck('fingerprint')->all();
}

/**
 * The SQL of every insert, update and delete $callback sent.
 *
 * @return list<string>
 */
function skipWrites(Closure $callback): array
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

/** A ScopeResolver that counts its calls. */
function countingResolver(): ScopeResolver
{
    $resolver = new class extends ScopeResolver
    {
        public int $calls = 0;

        public function resolve(): SyncReport
        {
            $this->calls++;

            return parent::resolve();
        }
    };
    app()->instance(ScopeResolver::class, $resolver);

    return $resolver;
}

it('records the fingerprint of a real sync and skips the next run before it reads the snapshot', function () {
    $dir = CatalogueFixture::make();
    $resolver = countingResolver();

    $this->artisan('catalogue:sync', ['--path' => $dir])->expectsOutputToContain("Catalogue synced from $dir")->assertSuccessful();
    $fingerprint = SyncFingerprint::of($dir);

    expect(recordedFingerprints())->toBe([$fingerprint])
        ->and(mb_strlen($fingerprint))->toBe(64)
        ->and($resolver->calls)->toBe(1);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    $this->artisan('catalogue:sync', ['--path' => $dir])
        ->expectsOutputToContain("unchanged since the last sync (fingerprint $fingerprint): skipped")
        ->doesntExpectOutputToContain('Catalogue synced')
        ->assertSuccessful();

    // One read of the recorded fingerprint, nothing else: no entity looked up, no scope resolved, nothing written.
    expect($queries)->toBe(['select `fingerprint` from `catalogue_fingerprints` order by `id` desc limit 1'])
        ->and($resolver->calls)->toBe(1)
        ->and(recordedFingerprints())->toBe([$fingerprint]);
});

it('syncs again when a snapshot file changes, and records the new fingerprint', function () {
    $dir = CatalogueFixture::make();
    $this->artisan('catalogue:sync', ['--path' => $dir])->assertSuccessful();
    $first = recordedFingerprints()[0];

    file_put_contents("$dir/people.jsonl", str_replace('"born":"1987-06-24"', '"born":"1987-06-25"', (string) file_get_contents("$dir/people.jsonl")));

    $this->artisan('catalogue:sync', ['--path' => $dir])->expectsOutputToContain('people: 1 updated')->assertSuccessful();

    expect(Person::query()->whereKey(Entity::query()->where('wikidata_qid', 'Q615')->value('id'))->value('born_on')->format('Y-m-d'))->toBe('1987-06-25')
        ->and(recordedFingerprints())->toBe([$first, SyncFingerprint::of($dir)])
        ->and(SyncFingerprint::of($dir))->not->toBe($first);
});

it('--force syncs an unchanged snapshot, writes nothing and records nothing new', function () {
    $dir = CatalogueFixture::make();
    $this->artisan('catalogue:sync', ['--path' => $dir])->assertSuccessful();

    $writes = skipWrites(function () use ($dir) {
        $this->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])
            ->expectsOutputToContain("Catalogue synced from $dir")
            ->expectsOutputToContain('people: 22 unchanged')
            ->doesntExpectOutputToContain('skipped')
            ->assertSuccessful();
    });

    expect($writes)->toBe([])
        ->and(recordedFingerprints())->toHaveCount(1);
});

it('--force repairs a database that was changed by hand, which a plain run does not see', function () {
    $dir = CatalogueFixture::make();
    $this->artisan('catalogue:sync', ['--path' => $dir])->assertSuccessful();
    $spells = Spell::query()->count();
    Spell::query()->orderBy('id')->limit(1)->delete();

    $this->artisan('catalogue:sync', ['--path' => $dir])->expectsOutputToContain('skipped')->assertSuccessful();
    expect(Spell::query()->count())->toBe($spells - 1);

    $this->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->expectsOutputToContain('spells: 1 created')->assertSuccessful();
    expect(Spell::query()->count())->toBe($spells);
});

it('--dry-run never skips and never records', function () {
    $dir = CatalogueFixture::make();

    $this->artisan('catalogue:sync', ['--path' => $dir, '--dry-run' => true])->expectsOutputToContain('Dry run: nothing was written')->assertSuccessful();
    expect(recordedFingerprints())->toBe([])
        ->and(Entity::query()->count())->toBe(0);

    // A real sync after a dry run is not skipped.
    $this->artisan('catalogue:sync', ['--path' => $dir])->expectsOutputToContain("Catalogue synced from $dir")->assertSuccessful();
    expect(recordedFingerprints())->toHaveCount(1);

    // A dry run of the recorded snapshot still runs.
    $this->artisan('catalogue:sync', ['--path' => $dir, '--dry-run' => true])
        ->expectsOutputToContain('Dry run: nothing was written')
        ->expectsOutputToContain('people: 22 unchanged')
        ->doesntExpectOutputToContain('skipped')
        ->assertSuccessful();
    expect(recordedFingerprints())->toHaveCount(1);
});

it('records nothing for a snapshot with errors, and a changed snapshot with errors is not skipped', function () {
    $dir = CatalogueFixture::make();
    $this->artisan('catalogue:sync', ['--path' => $dir])->assertSuccessful();
    $recorded = recordedFingerprints();

    file_put_contents("$dir/people.jsonl", str_replace('1987-06-24', '1987-02-30', (string) file_get_contents("$dir/people.jsonl")));

    $this->artisan('catalogue:sync', ['--path' => $dir])->expectsOutputToContain('1 error(s); nothing was written')->assertFailed();
    expect(recordedFingerprints())->toBe($recorded);
});

it('writes the fingerprint in the sync transaction', function () {
    $dir = CatalogueFixture::make();
    $base = DB::transactionLevel();
    $level = null;
    DB::listen(function ($query) use (&$level) {
        if (str_starts_with($query->sql, 'insert into `catalogue_fingerprints`')) {
            $level = DB::transactionLevel();
        }
    });

    app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir));

    expect($level)->toBeGreaterThan($base)
        ->and(recordedFingerprints())->toBe([SyncFingerprint::of($dir)]);
});

it('keeps the framework transaction manager when the caller already has a transaction open', function () {
    // The test itself runs in a transaction (RefreshDatabase): unsetting the manager there would drop the records of
    // the caller's transaction and its after-commit callbacks.
    $connection = DB::connection();
    $manager = (new ReflectionProperty($connection, 'transactionsManager'))->getValue($connection);
    $seen = [];
    DB::listen(function ($query) use ($connection, &$seen) {
        $seen[] = (new ReflectionProperty($connection, 'transactionsManager'))->getValue($connection);
    });

    expect(DB::transactionLevel())->toBeGreaterThan(0)
        ->and($manager)->not->toBeNull();
    app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make()));

    expect($seen)->not->toBeEmpty()
        ->and(array_unique(array_map(spl_object_id(...), $seen)))->toBe([spl_object_id($manager)])
        ->and((new ReflectionProperty($connection, 'transactionsManager'))->getValue($connection))->toBe($manager);
});

it('records nothing when the sync fails half way', function () {
    $dir = CatalogueFixture::make();
    app()->bind(EntityWriter::class, fn () => new class extends EntityWriter
    {
        public function replaceMatches(array $rows, string $from, string $to, ?array $sources = null): array
        {
            throw new RuntimeException('boom');
        }
    });

    expect(fn () => app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir)))->toThrow(RuntimeException::class, 'boom');
    expect(recordedFingerprints())->toBe([])
        ->and(Entity::query()->count())->toBe(0);
});

it('does not record a fingerprint that the newest row already has', function () {
    $dir = CatalogueFixture::make();
    $sync = app(CatalogueSync::class);

    $sync->run(CatalogueSnapshot::load($dir));
    $sync->run(CatalogueSnapshot::load($dir));
    expect(recordedFingerprints())->toHaveCount(1);

    // The same fingerprint again after another one is a new row: the newest row is what counts.
    CatalogueFingerprint::query()->create(['fingerprint' => str_repeat('0', 64)]);
    expect(CatalogueSync::unchanged($dir))->toBeNull();
    $sync->run(CatalogueSnapshot::load($dir));
    expect(CatalogueSync::unchanged($dir))->toBe(SyncFingerprint::of($dir))
        ->and(recordedFingerprints())->toHaveCount(3);
});

it('has no unchanged snapshot before the first sync', function () {
    expect(CatalogueSync::recorded())->toBeNull()
        ->and(CatalogueSync::unchanged(CatalogueFixture::make()))->toBeNull();
});

it('fingerprints the snapshot files, the content pack entities and the sync code', function () {
    $dir = CatalogueFixture::make();
    $labels = array_keys(SyncFingerprint::parts($dir));

    expect($labels)->toContain('snapshot/people.jsonl', 'snapshot/martj42/matches.jsonl', 'snapshot/team-name-links.json', 'pack/entities.json')
        ->and($labels)->toContain('code/CatalogueSync.php', 'code/CatalogueSnapshot.php', 'code/EntityWriter.php', 'code/Reconciler.php')
        ->and(SyncFingerprint::of($dir))->toBe(SyncFingerprint::of($dir));

    $base = SyncFingerprint::of($dir);

    // A byte in a file.
    file_put_contents("$dir/stadiums.jsonl", (string) file_get_contents("$dir/stadiums.jsonl")."\n");
    $edited = SyncFingerprint::of($dir);
    expect($edited)->not->toBe($base);

    // A file that appears, and one that moves to another name.
    file_put_contents("$dir/team-name-links.json", '[]');
    $added = SyncFingerprint::of($dir);
    expect($added)->not->toBe($edited);
    rename("$dir/martj42/shootouts.jsonl", "$dir/martj42/team_names2.jsonl");
    expect(SyncFingerprint::of($dir))->not->toBe($added);
});

it('fingerprints every PHP file under app/Catalogue, the catalogue config, the models and enums the sync uses and the migrations', function () {
    $labels = array_keys(SyncFingerprint::parts(CatalogueFixture::make()));

    expect($labels)->toContain('code/Fetch/Competitions.php', 'code/Fetch/Github/GithubSourceFetcher.php', 'code/Checks/ReferenceChecks.php', 'code/Identity/IdentityResolver.php')
        ->and($labels)->toContain('config/catalogue.php', 'app/Models/FootballMatch.php', 'app/Models/Edition.php', 'app/Enums/FactSource.php')
        ->and(array_values(array_filter($labels, fn (string $label) => str_starts_with($label, 'migrations/'))))->toContain('migrations/2026_12_03_100300_create_matches_table.php')
        ->and(array_values(array_filter($labels, fn (string $label) => str_starts_with($label, 'app/Http/') || str_starts_with($label, 'app/Console/'))))->toBe([]);
});

it('fingerprints the classes outside app/Catalogue that the sync uses, with their own imports', function () {
    $labels = array_keys(SyncFingerprint::parts(CatalogueFixture::make()));

    expect($labels)->toContain('app/Support/TextNormalizer.php', 'app/Content/ContentPack.php', 'app/Content/SyncReport.php');
});

it('follows grouped, aliased, fully qualified and same-namespace references transitively', function () {
    $root = sys_get_temp_dir().'/fingerprint-app-'.uniqid();
    foreach (['Models', 'Support', 'Deep'] as $dir) {
        mkdir("$root/$dir", 0777, true);
    }
    file_put_contents("$root/Models/A.php", "<?php\nnamespace App\\Models;\nclass A { public function b(): B { return new B(); } }\n");
    file_put_contents("$root/Models/B.php", "<?php\nnamespace App\\Models;\nclass B {}\n");
    file_put_contents("$root/Models/C.php", "<?php\nnamespace App\\Models;\nuse App\\Deep\\Leaf;\nclass C {}\n");
    file_put_contents("$root/Models/Unused.php", "<?php\nnamespace App\\Models;\nclass Unused {}\n");
    file_put_contents("$root/Support/Helper.php", "<?php\nnamespace App\\Support;\nclass Helper {}\n");
    file_put_contents("$root/Support/Other.php", "<?php\nnamespace App\\Support;\nclass Other {}\n");
    file_put_contents("$root/Deep/Leaf.php", "<?php\nnamespace App\\Deep;\nclass Leaf {}\n");
    $source = "$root/Caller.php";
    file_put_contents($source, "<?php\nnamespace App\\Catalogue;\nuse App\\Models\\{A, C as Renamed};\nuse App\\Support\\Helper as H;\nuse Illuminate\\Support\\Str;\nclass Caller { public function x() { return \\App\\Support\\Other::class; } }\n");

    $labels = array_keys(SyncFingerprint::dependencies([$source], $root));

    File::deleteDirectory($root);

    expect($labels)->toBe(['app/Deep/Leaf.php', 'app/Models/A.php', 'app/Models/B.php', 'app/Models/C.php', 'app/Support/Helper.php', 'app/Support/Other.php']);
});

it('fingerprints the content pack entities.json', function () {
    $dir = CatalogueFixture::make();
    $pack = ContentPackFixture::make();
    config(['content.path' => $pack]);
    $base = SyncFingerprint::of($dir);

    file_put_contents("$pack/quickfire.json", (string) file_get_contents("$pack/quickfire.json")."\n");
    expect(SyncFingerprint::of($dir))->toBe($base);

    file_put_contents("$pack/entities.json", (string) file_get_contents("$pack/entities.json")."\n");
    expect(SyncFingerprint::of($dir))->not->toBe($base);
});

it('db:seed skips an unchanged catalogue snapshot with one line and the scopes still resolve', function () {
    config(['content.catalogue_path' => CatalogueFixture::make()]);

    $this->artisan('db:seed', ['--force' => true])->expectsOutputToContain('matches: 11 created')->assertSuccessful();
    $fingerprint = SyncFingerprint::of(config('content.catalogue_path'));
    expect(recordedFingerprints())->toBe([$fingerprint]);

    $entities = Entity::query()->count();
    $resolver = countingResolver();
    $this->artisan('db:seed', ['--force' => true])
        ->expectsOutputToContain("Catalogue snapshot unchanged since the last sync (fingerprint $fingerprint): skipped.")
        ->doesntExpectOutputToContain('people: 22 unchanged')
        ->assertSuccessful();

    // ScopeSeeder runs after the catalogue seeder either way: it picks up the content that changed.
    expect($resolver->calls)->toBe(1)
        ->and(Entity::query()->count())->toBe($entities)
        ->and(recordedFingerprints())->toBe([$fingerprint]);
});

it('db:seed syncs a changed snapshot and syncs again once the record is gone', function () {
    $dir = CatalogueFixture::make();
    config(['content.catalogue_path' => $dir]);
    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

    file_put_contents("$dir/people.jsonl", str_replace('"born":"1987-06-24"', '"born":"1987-06-25"', (string) file_get_contents("$dir/people.jsonl")));
    $this->artisan('db:seed', ['--force' => true])->expectsOutputToContain('people: 1 updated')->assertSuccessful();
    expect(recordedFingerprints())->toHaveCount(2);

    CatalogueFingerprint::query()->delete();
    $this->artisan('db:seed', ['--force' => true])->expectsOutputToContain('people: 22 unchanged')->assertSuccessful();
    expect(recordedFingerprints())->toBe([SyncFingerprint::of($dir)]);
});

it('CatalogueSeeder reads nothing of the snapshot when it skips', function () {
    $dir = CatalogueFixture::make();
    config(['content.catalogue_path' => $dir]);
    $this->seed(CatalogueSeeder::class);

    $lookups = CatalogueFixture::kindLookups(fn () => $this->seed(CatalogueSeeder::class));

    expect($lookups)->toBe(0);
});

it('queues no job and dispatches no broadcast or after-commit event in a sync, a dry run or a failed run, and gives the transaction manager back', function () {
    // CatalogueSync leaves the framework's transactions manager out while it runs (its nested transactions made a
    // full sync quadratic): an after-commit callback, event or job registered inside it would run at once, or never.
    Queue::fake();
    $manager = app('db.transactions');
    $held = fn () => (new ReflectionProperty(Connection::class, 'transactionsManager'))->getValue(DB::connection());
    expect($held())->toBe($manager);
    $dispatched = [];
    Event::listen('*', function (string $name, array $payload) use (&$dispatched) {
        foreach ($payload as $event) {
            if ($event instanceof ShouldBroadcast || $event instanceof ShouldDispatchAfterCommit) {
                $dispatched[] = $event::class;
            }
        }
    });
    $dir = CatalogueFixture::make();

    app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir), true);
    app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir));
    app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir), true);

    app()->bind(EntityWriter::class, fn () => new class extends EntityWriter
    {
        public function replaceMatches(array $rows, string $from, string $to, ?array $sources = null): array
        {
            throw new RuntimeException('boom');
        }
    });
    expect(fn () => app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make())))->toThrow(RuntimeException::class, 'boom');

    Queue::assertNothingPushed();
    expect($dispatched)->toBe([])
        ->and($held())->toBe($manager);
});
