<?php

use App\Catalogue\Fetch\GithubFiles;
use App\Content\Drafting\Datasets;
use App\Content\Generation\Associations\SourceUrl;

it('links a Wikidata statement ref to the statement on its item', function () {
    $ref = 'q615$2E11C08A-1D52-4B0B-8C8E-0B8D4C3F6E11';

    expect(SourceUrl::ofRef($ref, 'spells', '2026-12-01'))->toBe([
        'url' => 'https://www.wikidata.org/wiki/Q615#'.$ref,
        'note' => "catalogue spells {$ref} retrieved 2026-12-01",
    ]);
});

it('links a GitHub line ref to the line at the pinned commit', function () {
    $sha = Datasets::SHAS[Datasets::OPENFOOTBALL_EURO];
    $ref = GithubFiles::lineRef(Datasets::OPENFOOTBALL_EURO, $sha, '2021--europe/squads/scotland.txt', 5);

    expect(SourceUrl::ofRef($ref, 'squads', '2026-12-02'))->toBe([
        'url' => "https://github.com/openfootball/euro/blob/{$sha}/2021--europe/squads/scotland.txt#L5",
        'note' => "catalogue squads {$ref} retrieved 2026-12-02",
    ]);
});

it('links a JSON pointer ref to the file and keeps the pointer in the note', function () {
    $sha = Datasets::SHAS[Datasets::OPENFOOTBALL_FOOTBALL_JSON];
    $ref = GithubFiles::pointerRef(Datasets::OPENFOOTBALL_FOOTBALL_JSON, $sha, '2024-25/uefa.cl.json', ['matches', 3]);

    $source = SourceUrl::ofRef($ref, 'honours', '2026-12-02');

    expect($source['url'])->toBe("https://github.com/openfootball/football.json/blob/{$sha}/2024-25/uefa.cl.json")
        ->and($source['note'])->toBe("catalogue honours {$ref} retrieved 2026-12-02")
        ->and($source['note'])->toContain('#/matches/3');
});

// A league title's ref is the season file itself: App\Catalogue\FactIndex cuts the fragment of a match ref.
it('links a ref of a whole file to the file', function () {
    $sha = Datasets::SHAS[Datasets::OPENFOOTBALL_ENGLAND];
    $ref = Datasets::OPENFOOTBALL_ENGLAND."@{$sha}:2000-01/1-premierleague.txt";

    expect(SourceUrl::ofRef($ref, 'honours', null))->toBe([
        'url' => "https://github.com/openfootball/england/blob/{$sha}/2000-01/1-premierleague.txt",
        'note' => "catalogue honours {$ref}",
    ]);
});

it('refuses a GitHub ref at another commit than the pinned one', function () {
    $ref = GithubFiles::lineRef(Datasets::OPENFOOTBALL_EURO, str_repeat('0', 40), '2021--europe/squads/scotland.txt', 5);

    SourceUrl::ofRef($ref, 'squads', '2026-12-02');
})->throws(RuntimeException::class, 'openfootball/euro');

it('refuses a ref it cannot read', function (string $ref) {
    SourceUrl::ofRef($ref, 'squads', '2026-12-02');
})->with([
    'unknown repository' => ['openfootball/nowhere@'.str_repeat('0', 40).':a.txt#L1'],
    'unknown fragment' => [Datasets::OPENFOOTBALL_EURO.'@'.Datasets::SHAS[Datasets::OPENFOOTBALL_EURO].':a.txt#winner'],
    'free text' => ['somewhere'],
    'a statement of no item' => ['$2E11C08A'],
])->throws(RuntimeException::class);

it('links a fact without a ref to the item of its entity', function () {
    expect(SourceUrl::ofEntity('Q615', 'people.born_year'))->toBe([
        'url' => 'https://www.wikidata.org/wiki/Q615',
        'note' => 'catalogue people.born_year',
    ]);
});
