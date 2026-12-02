<?php

use App\Catalogue\Fetch\EditionDuplicates;

/** @return array<string, mixed> */
function dupEdition(string $qid, string $key, string $season, int $teams): array
{
    return [
        'key' => $key, 'competition' => 'Q1', 'qid' => $qid, 'season' => $season, 'start' => null, 'end' => null,
        'teams' => array_map(fn (int $n): array => ['team' => "Q{$n}", 'ref' => null], $teams === 0 ? [] : range(1, $teams)),
        'winners' => [], 'ref' => null,
    ];
}

it('keeps every edition when no two share a competition and season', function () {
    $editions = [dupEdition('Q10', 'serie_a', '2020-21', 0), dupEdition('Q11', 'serie_a', '2021-22', 0), dupEdition('Q12', 'la_liga', '2020-21', 0)];

    $result = EditionDuplicates::resolve($editions);

    expect($result['kept'])->toBe($editions)
        ->and($result['dropped'])->toBe([]);
});

it('keeps the one edition of a season that lists teams and drops the others, which are other tiers carrying the competition', function () {
    $la = dupEdition('Q16600574', 'la_liga', '2014-15', 20);
    $segunda = dupEdition('Q16972546', 'la_liga', '2014-15', 0);
    $other = dupEdition('Q5', 'la_liga', '2015-16', 0);

    $result = EditionDuplicates::resolve([$segunda, $la, $other]);

    expect($result['kept'])->toBe([$la, $other])
        ->and($result['dropped'])->toHaveCount(1)
        ->and($result['dropped'][0]['qid'])->toBe('Q16972546')
        ->and($result['dropped'][0]['reason'])->toContain('Q16600574');
});

it('drops every edition of a season that several list or none lists, since nothing tells the real one', function (int $first, int $second) {
    $result = EditionDuplicates::resolve([dupEdition('Q2245619', 'serie_a', '1921-22', $first), dupEdition('Q1675091', 'serie_a', '1921-22', $second)]);

    expect($result['kept'])->toBe([])
        ->and(array_column($result['dropped'], 'qid'))->toBe(['Q2245619', 'Q1675091'])
        ->and($result['dropped'][0]['reason'])->toContain('serie_a')->toContain('1921-22');
})->with([
    'none lists teams' => [0, 0],
    'both list teams' => [3, 4],
]);
