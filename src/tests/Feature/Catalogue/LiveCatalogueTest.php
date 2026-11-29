<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\Fetch\CatalogueFetcher;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Catalogue\Fetch\TeamClassifier;
use App\Enums\Confederation;

// The committed catalogue snapshot (database/catalogue): what db:seed loads with catalogue:sync on every deploy.
// Checked here without loading it into the database.

const LIVE_CATALOGUE_FILES = ['person' => 'people', 'club' => 'clubs', 'nation' => 'nations', 'stadium' => 'stadiums'];

/** The committed snapshot, loaded once for the whole file (it holds thousands of lines). */
function liveCatalogue(): CatalogueSnapshot
{
    static $snapshot = null;

    return $snapshot ??= CatalogueSnapshot::load(database_path('catalogue'));
}

it('loads with zero errors', function () {
    $snapshot = liveCatalogue();

    expect($snapshot->errors())->toBe([]);
    foreach (LIVE_CATALOGUE_FILES as $file) {
        expect($snapshot->lines($file))->not->toBeEmpty();
    }
});

it('is byte for byte what SnapshotWriter writes: keys in order, lines, spells and club stadiums sorted', function () {
    foreach (LIVE_CATALOGUE_FILES as $file) {
        expect(SnapshotWriter::encode($file, liveCatalogue()->lines($file)))
            ->toBe((string) file_get_contents(database_path("catalogue/{$file}.jsonl")), "{$file}.jsonl");
    }
});

it('holds every content pack entity under its pack kind', function () {
    $pack = json_decode((string) file_get_contents(database_path('content/entities.json')), true, flags: JSON_THROW_ON_ERROR);
    $qids = [];
    foreach (LIVE_CATALOGUE_FILES as $file) {
        $qids[$file] = array_flip(array_column(liveCatalogue()->lines($file), 'qid'));
    }

    // Competitions have no snapshot file: catalogue:fetch takes only the kinds above.
    $checked = 0;
    expect($pack)->not->toBeEmpty();
    foreach ($pack as $entity) {
        if (! isset(LIVE_CATALOGUE_FILES[$entity['kind']])) {
            continue;
        }
        expect(isset($qids[LIVE_CATALOGUE_FILES[$entity['kind']]][$entity['qid']]))->toBeTrue("{$entity['kind']} {$entity['qid']}");
        $checked++;
    }
    expect($checked)->toBe(count(array_filter($pack, fn (array $entity) => $entity['kind'] !== 'competition')));
});

it('has no spell at a team on the reviewed exclusion list', function () {
    $spells = 0;
    foreach (liveCatalogue()->lines('people') as $person) {
        foreach ($person['spells'] as $spell) {
            expect(isset(TeamClassifier::EXCLUDED_TEAMS[$spell['club']]))->toBeFalse("spell of {$person['qid']} at {$spell['club']}");
            $spells++;
        }
    }

    $clubs = array_flip(array_column(liveCatalogue()->lines('clubs'), 'qid'));
    expect($spells)->toBeGreaterThan(0)
        ->and(array_intersect_key(TeamClassifier::EXCLUDED_TEAMS, $clubs))->toBe([]);
});

it('holds no quarantined item and no reference to one', function () {
    foreach (LIVE_CATALOGUE_FILES as $file) {
        foreach (liveCatalogue()->lines($file) as $row) {
            $references = [
                $row['qid'],
                $row['nation'] ?? null,
                ...array_column($row['spells'] ?? [], 'club'),
                ...array_column($row['stadiums'] ?? [], 'stadium'),
            ];
            expect(array_intersect_key(CatalogueFetcher::QUARANTINED, array_flip(array_filter($references))))
                ->toBe([], "{$file} {$row['qid']}");
        }
    }
});

/**
 * The QIDs in the first column of the table under a "### $heading" section of database/catalogue/README.md.
 *
 * @return list<string>
 */
function liveCatalogueReadmeQids(string $heading): array
{
    $readme = (string) file_get_contents(database_path('catalogue/README.md'));
    $start = mb_strpos($readme, "### {$heading}\n");
    expect($start)->not->toBeFalse("README section \"{$heading}\"");
    $section = mb_substr($readme, (int) $start + mb_strlen("### {$heading}\n"));
    $end = mb_strpos($section, "\n#");
    $section = $end === false ? $section : mb_substr($section, 0, $end);
    preg_match_all('/^\| (Q[1-9]\d*) \|/m', $section, $m);

    return $m[1];
}

it('gives every nation a confederation key, one of the six or null', function () {
    $values = array_map(fn (Confederation $c) => $c->value, Confederation::cases());
    // A line without the key is not loaded at all (CatalogueSnapshot::KEYS), so the file must load in full.
    expect(liveCatalogue()->lines('nations'))->toHaveCount(count(file(database_path('catalogue/nations.jsonl'))));
    foreach (liveCatalogue()->lines('nations') as $nation) {
        expect($nation)->toHaveKey('confederation')
            ->and($nation['confederation'] === null || in_array($nation['confederation'], $values, true))->toBeTrue($nation['qid']);
    }
    expect($values)->toBe(['UEFA', 'CONMEBOL', 'CONCACAF', 'CAF', 'AFC', 'OFC']);
});

it('gives every nation with a FIFA code a confederation, except those the README lists with the reason', function () {
    $without = [];
    foreach (liveCatalogue()->lines('nations') as $nation) {
        if ($nation['fifa_code'] !== null && $nation['confederation'] === null) {
            $without[] = $nation['qid'];
        }
    }

    expect(liveCatalogueReadmeQids('Nations with a FIFA code and no confederation'))->toBe($without);
});

it('lists every nation without a FIFA code in the README with the reason', function () {
    $without = [];
    foreach (liveCatalogue()->lines('nations') as $nation) {
        if ($nation['fifa_code'] === null) {
            $without[] = $nation['qid'];
        }
    }

    expect(liveCatalogueReadmeQids('Nations without a FIFA code'))->toBe($without);
});

it('gives the hand-checked nations their FIFA code and confederation', function () {
    $nations = collect(liveCatalogue()->lines('nations'))->keyBy('qid');

    foreach ([
        'Q21' => ['ENG', 'UEFA'], 'Q55' => ['NED', 'UEFA'], 'Q155' => ['BRA', 'CONMEBOL'], 'Q408' => ['AUS', 'AFC'],
        'Q801' => ['ISR', 'UEFA'], 'Q232' => ['KAZ', 'UEFA'], 'Q233' => ['MLT', 'UEFA'], 'Q398' => ['BHR', 'AFC'],
    ] as $qid => [$code, $confederation]) {
        expect([$nations[$qid]['fifa_code'] ?? null, $nations[$qid]['confederation'] ?? null])->toBe([$code, $confederation], $qid);
    }
});
