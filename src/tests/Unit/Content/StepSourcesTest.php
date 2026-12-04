<?php

use App\Content\Generation\StepSources;
use App\Enums\FactSource;
use Carbon\CarbonImmutable;

it('links a Wikidata statement to the page of its item', function () {
    expect(StepSources::forRow(FactSource::Wikidata, 'q379$A5670124-X', 'P54', CarbonImmutable::parse('2026-11-29')))->toBe([
        'url' => 'https://www.wikidata.org/wiki/Q379',
        'note' => 'Wikidata P54: q379$A5670124-X, retrieved 2026-11-29',
    ]);
});

it('links a line of a GitHub file to that line at the pinned commit', function () {
    expect(StepSources::forRow(FactSource::Openfootball, 'owner/repo@0123abcd:dir/file.txt#L12', 'goal', null))->toBe([
        'url' => 'https://github.com/owner/repo/blob/0123abcd/dir/file.txt#L12',
        'note' => 'openfootball goal: owner/repo@0123abcd:dir/file.txt#L12',
    ]);
});

it('links a JSON pointer to the file and keeps the pointer in the note', function () {
    expect(StepSources::forRow(FactSource::Openfootball, 'owner/repo@0123abcd:1930/cup.json#/0/1', 'goal', null))->toBe([
        'url' => 'https://github.com/owner/repo/blob/0123abcd/1930/cup.json',
        'note' => 'openfootball goal: owner/repo@0123abcd:1930/cup.json#/0/1',
    ]);
});

it('names the martj42 repository in the note', function () {
    expect(StepSources::forRow(FactSource::Martj42, 'martj42/international_results@ca84:goalscorers.csv#L2', 'goal', CarbonImmutable::parse('2026-12-02')))->toBe([
        'url' => 'https://github.com/martj42/international_results/blob/ca84/goalscorers.csv#L2',
        'note' => 'martj42/international_results goal: martj42/international_results@ca84:goalscorers.csv#L2, retrieved 2026-12-02',
    ]);
});

it('says how many rows a counted clue stands on', function () {
    $source = StepSources::forRow(FactSource::Openfootball, 'owner/repo@0123abcd:dir/file.txt#L12', 'goals', CarbonImmutable::parse('2026-12-02'), rows: 3);

    expect($source['note'])->toBe('openfootball goals: owner/repo@0123abcd:dir/file.txt#L12, retrieved 2026-12-02 (1 of 3 rows)');
});

it('gives no source for a reference that has no page', function (FactSource $source, ?string $ref) {
    expect(StepSources::forRow($source, $ref, 'goal', null))->toBeNull();
})->with([
    [FactSource::Wikidata, 'nonsense'],
    [FactSource::Openfootball, 'nonsense'],
    [FactSource::Martj42, 'nonsense'],
    [FactSource::Wikidata, null],
    [FactSource::Openfootball, null],
    [FactSource::Openfootball, ''],
    [FactSource::Wikidata, 'owner/repo@0123abcd:dir/file.txt#L12'],
    [FactSource::Openfootball, 'q379$A5670124-X'],
]);

it('links a plain column to the page of its item', function () {
    expect(StepSources::forColumn('Q81888', 'P571 inception'))->toBe([
        'url' => 'https://www.wikidata.org/wiki/Q81888',
        'note' => 'Wikidata P571 inception: Q81888',
    ]);
});
