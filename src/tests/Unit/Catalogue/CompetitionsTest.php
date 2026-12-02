<?php

use App\Catalogue\Fetch\Competitions;
use App\Enums\CompetitionType;

/*
 * The fixed set of competitions the catalogue imports.
 */

it('names the eight imported competitions by the keys the openfootball rows use', function () {
    expect(Competitions::keys())->toBe([
        'premier_league', 'bundesliga', 'la_liga', 'serie_a', 'ligue_1', 'champions_league', 'world_cup', 'euro',
    ])
        ->and(Competitions::qids())->toBe(['Q9448', 'Q82595', 'Q324867', 'Q15804', 'Q13394', 'Q18756', 'Q19317', 'Q260858']);
});

it('has a unique QID, a type, edition classes and a nation for a league only, for every competition', function () {
    $qids = [];
    foreach (Competitions::ALL as $key => $competition) {
        expect($competition['qid'])->toMatch('/^Q[1-9]\d*$/')
            ->and($qids)->not->toContain($competition['qid'])
            ->and($competition['type'])->toBeInstanceOf(CompetitionType::class)
            ->and($competition['classes'])->not->toBe([])
            ->and($competition['nation'] !== null)->toBe($competition['type'] === CompetitionType::League, $key)
            ->and($competition['members'])->toBe($competition['type'] === CompetitionType::League, $key);
        $qids[] = $competition['qid'];
    }
});

it('finds the key of a QID and the QID of a key, and refuses an unknown key', function () {
    expect(Competitions::keyOf('Q15804'))->toBe('serie_a')
        ->and(Competitions::keyOf('Q1'))->toBeNull()
        ->and(Competitions::qidOf('euro'))->toBe('Q260858')
        ->and(fn () => Competitions::qidOf('copa_america'))->toThrow(InvalidArgumentException::class, 'Unknown competition "copa_america".');
});
