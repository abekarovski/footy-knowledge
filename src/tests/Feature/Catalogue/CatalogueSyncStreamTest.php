<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync;
use App\Catalogue\EntityWriter;
use App\Models\Entity;
use App\Models\Person;
use App\Models\Spell;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;

// The sync reads people in chunks of 1000 (CatalogueSync::CHUNK); a snapshot of more than two chunks syncs the same.

afterEach(function () {
    CatalogueFixture::cleanup();
});

it('syncs more people than one chunk, and a second run writes nothing', function () {
    $extra = 2100;
    $dir = CatalogueFixture::make(['people' => function (array $lines) use ($extra): array {
        $template = array_values(array_filter($lines, fn (array $line) => $line['qid'] === 'Q1835'))[0];
        for ($i = 0; $i < $extra; $i++) {
            $lines[] = [...$template, 'qid' => 'Q'.(100000000 + $i), 'name' => "Generated Player $i"];
        }

        return $lines;
    }]);
    $sync = app(CatalogueSync::class);

    $report = $sync->run(CatalogueSnapshot::load($dir));

    $people = count(CatalogueFixture::lines('people')) + $extra;
    expect($report->count('people', 'created'))->toBe($people)
        ->and(Person::query()->count())->toBe($people)
        ->and(Entity::query()->where('name', 'Generated Player 2099')->count())->toBe(1)
        ->and(Spell::query()->count())->toBe(45 + 2 * $extra);

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $again = $sync->run(CatalogueSnapshot::load($dir));

    expect($writes)->toBe([])
        ->and($again->changed())->toBeFalse()
        ->and($again->count('people', 'unchanged'))->toBe($people);
});

it('leaves the transactions manager out while it runs and puts it back after, also after a failure', function () {
    // Only the sync's own outermost transaction runs without the manager (a caller's open transaction keeps it, see
    // CatalogueSyncSkipTest), so leave the test's transaction first; the runs are dry runs, which write nothing.
    DB::rollBack(0);
    expect(DB::transactionLevel())->toBe(0);

    $managerOf = fn () => (fn () => $this->transactionsManager)->call(DB::connection());
    $manager = $managerOf();
    expect($manager)->toBe(app('db.transactions'));

    $during = 'not seen';
    DB::listen(function () use (&$during, $managerOf) {
        $during = $managerOf();
    });
    app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make()), true);
    expect($during)->toBeNull()
        ->and($managerOf())->toBe($manager);

    // A snapshot that fails inside the transaction (an entity of another kind is caught before it, so break the writer).
    app()->bind(EntityWriter::class, fn () => new class extends EntityWriter
    {
        public function replaceMatches(array $rows, string $from, string $to, ?array $sources = null): array
        {
            throw new RuntimeException('boom');
        }
    });
    expect(fn () => app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make()), true))->toThrow(RuntimeException::class, 'boom');
    expect($managerOf())->toBe($manager);
});
