<?php

use App\Catalogue\Fetch\PositionResolver;
use App\Catalogue\Fetch\TeamClassifier;
use App\Enums\Position;

/*
 * TeamClassifier and PositionResolver on the recorded Wikidata items of tests/Fixtures/catalogue/wikidata
 * (recording date and source in its README.md).
 */

/** @return array<string, array<string, mixed>> the recorded entities, keyed by QID */
function recordedWikidataItems(): array
{
    static $items = null;

    return $items ??= json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/catalogue/wikidata/entities.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, mixed> */
function recordedWikidataItem(string $qid): array
{
    return recordedWikidataItems()[$qid] ?? throw new RuntimeException("{$qid} is not recorded");
}

it('classifies teams by their P31 classes and the reviewed exclusion list', function (string $qid, string $expected) {
    expect(TeamClassifier::classify($qid, recordedWikidataItem($qid)))->toBe($expected);
})->with([
    'FC Barcelona (men\'s association football team)' => ['Q7156', 'club'],
    'Sporting CP (association football club)' => ['Q75729', 'club'],
    'FC Barcelona Femení (women\'s association football team)' => ['Q522899', 'club'],
    'Portugal men\'s national team' => ['Q267245', 'national'],
    'England men\'s national team' => ['Q47762', 'national'],
    'Spain women\'s national team' => ['Q847623', 'national'],
    'Sporting CP Youth and Academy (only association football club, on the exclusion list)' => ['Q7579547', 'excluded'],
    'Real Madrid Castilla (reserve team)' => ['Q12217', 'excluded'],
    'Manchester United Reserves and Academy (association football academy)' => ['Q2593147', 'excluded'],
    'Brazil under-23 (national Olympic football team)' => ['Q899189', 'excluded'],
    'Borussia Dortmund II (club classes only, on the exclusion list)' => ['Q865720', 'excluded'],
    'Valencia CF Mestalla (association football club only, on the exclusion list)' => ['Q918044', 'excluded'],
    'Clemson Tigers men\'s soccer (college sports team)' => ['Q5131580', 'excluded'],
    'Boca Juniors (only sports club, P641 association football)' => ['Q170703', 'club'],
    'A.E.K. (only multi-sports club and sports club, P641 association football)' => ['Q2819143', 'club'],
    'Portland Timbers 2 (only association football team, P641 association football, on the exclusion list)' => ['Q18343817', 'excluded'],
    'Pescara Calcio a 5 (only football club, P641 futsal)' => ['Q3900679', 'unknown'],
    'Legia Warsaw (only sports club and multi-sports club, no P641)' => ['Q1812607', 'unknown'],
    'FC Barcelona the company (multi-sports club and not-for-profit organization, P641 association football)' => ['Q3091261', 'unknown'],
]);

it('counts a team of generic classes only as a club when its P641 holds association football', function () {
    $boca = recordedWikidataItem('Q170703');
    expect(TeamClassifier::classes($boca))->toBe(['Q847017'])
        ->and(array_intersect_key(array_flip(TeamClassifier::classes($boca)), TeamClassifier::GENERIC_CLASSES))->not->toBeEmpty();

    foreach ($boca['claims']['P641'] as $i => $statement) {
        $boca['claims']['P641'][$i]['rank'] = 'deprecated';
    }
    $withoutSport = recordedWikidataItem('Q170703');
    unset($withoutSport['claims']['P641']);

    expect(TeamClassifier::classify('Q170703', $boca))->toBe(TeamClassifier::UNKNOWN)
        ->and(TeamClassifier::classify('Q170703', $withoutSport))->toBe(TeamClassifier::UNKNOWN);
});

it('counts professional sports team and nonprofit organization as generic classes too', function () {
    $item = fn (array $classes, string $sport) => ['claims' => [
        'P31' => array_map(fn (string $class) => [
            'rank' => 'normal',
            'mainsnak' => ['snaktype' => 'value', 'datavalue' => ['type' => 'wikibase-entityid', 'value' => ['id' => $class]]],
        ], $classes),
        'P641' => [[
            'rank' => 'normal',
            'mainsnak' => ['snaktype' => 'value', 'datavalue' => ['type' => 'wikibase-entityid', 'value' => ['id' => $sport]]],
        ]],
    ]];

    // CE L'Hospitalet (Q856225) and Dresdner SC (Q300355) on 2026-11-29.
    expect(TeamClassifier::classify('Q856225', $item(['Q847017', 'Q15944511', 'Q20639856'], 'Q2736')))->toBe(TeamClassifier::CLUB)
        ->and(TeamClassifier::classify('Q300355', $item(['Q13580678', 'Q847017', 'Q163740'], 'Q2736')))->toBe(TeamClassifier::CLUB)
        ->and(TeamClassifier::classify('Q1', $item(['Q163740'], 'Q5372')))->toBe(TeamClassifier::UNKNOWN);
});

it('sends the spells of a multi-sports club to its own football club item', function () {
    expect(TeamClassifier::SECTIONS)->toHaveKey('Q2819143')
        ->and(TeamClassifier::SECTIONS['Q2819143'])->toBe('Q201584')
        ->and(TeamClassifier::classify('Q201584', recordedWikidataItem('Q201584')))->toBe(TeamClassifier::CLUB)
        // Legia Warsaw's multi-sport item has no P641, so only SECTIONS keeps its spells.
        ->and(TeamClassifier::SECTIONS['Q1812607'] ?? null)->toBe('Q193749')
        ->and(TeamClassifier::classify('Q1812607', recordedWikidataItem('Q1812607')))->toBe(TeamClassifier::UNKNOWN);
    foreach (TeamClassifier::SECTIONS as $team => $club) {
        expect(TeamClassifier::SECTIONS)->not->toHaveKey($club, "{$team} -> {$club}");
    }
});

it('keeps the exclusion list for teams P31 cannot tell apart from a club', function () {
    expect(TeamClassifier::EXCLUDED_TEAMS)->toHaveKey('Q7579547')
        ->and(TeamClassifier::classes(recordedWikidataItem('Q7579547')))->toBe(['Q476028'])
        ->and(TeamClassifier::classify('Q7579547', ['claims' => []]))->toBe(TeamClassifier::EXCLUDED);
});

it('leaves a team with no recognised class unknown, and an item without P31 too', function () {
    $handballTeam = ['claims' => ['P31' => [[
        'rank' => 'normal',
        'mainsnak' => ['snaktype' => 'value', 'datavalue' => ['type' => 'wikibase-entityid', 'value' => ['id' => 'Q10517054']]],
    ]]]];

    expect(TeamClassifier::classify('Q1', $handballTeam))->toBe(TeamClassifier::UNKNOWN)
        ->and(TeamClassifier::classify('Q2', ['claims' => []]))->toBe(TeamClassifier::UNKNOWN);
});

it('ignores deprecated P31 statements', function () {
    $item = recordedWikidataItem('Q7156');
    foreach ($item['claims']['P31'] as $i => $statement) {
        $item['claims']['P31'][$i]['rank'] = 'deprecated';
    }

    expect(TeamClassifier::classify('Q7156', $item))->toBe(TeamClassifier::UNKNOWN);
});

it('gives a national team the country it plays for: P1532 before P17', function () {
    // England's P17 is the United Kingdom (Q145); P1532 (country for sport) is England (Q21).
    expect(TeamClassifier::nationOf(recordedWikidataItem('Q47762')))->toBe('Q21')
        ->and(TeamClassifier::nationOf(recordedWikidataItem('Q267245')))->toBe('Q45')
        ->and(TeamClassifier::nationOf(['claims' => []]))->toBeNull();
});

it('maps P413 positions to a group by walking P279 up to three levels', function () {
    $fetched = [];
    $resolver = new PositionResolver(function (array $qids) use (&$fetched): array {
        $fetched[] = $qids;

        return array_intersect_key(recordedWikidataItems(), array_flip($qids));
    });

    $groups = $resolver->resolve([
        'Q201330', // goalkeeper: a group itself
        'Q268258', // centre-back -> defender
        'Q124355618', // right-back -> full-back -> defender
        'Q8025128', // wing half -> midfielder
        'Q114358150', // right winger -> winger (Q11681748, on OVERRIDES and WALK_OVERRIDES): midfielder before forward
        'Q543457', // forward (ice hockey) -> attacker (on OVERRIDES, not on WALK_OVERRIDES): never a group
        'Q65658786', // left-back: no P279 at all
        'Q2827965', // winger (ice hockey) -> forward (Q543457) -> attacker: never a group
        'Q172964', // goalkeeper (any sport): on OVERRIDES
        'Q3446915', // attacker: on OVERRIDES
        'Q3522468', // libero: on OVERRIDES
    ]);

    expect($groups)->toBe([
        'Q201330' => Position::Goalkeeper,
        'Q268258' => Position::Defender,
        'Q124355618' => Position::Defender,
        'Q8025128' => Position::Midfielder,
        'Q114358150' => Position::Midfielder,
        'Q543457' => null,
        'Q65658786' => null,
        'Q2827965' => null,
        'Q172964' => Position::Goalkeeper,
        'Q3446915' => Position::Forward,
        'Q3522468' => Position::Defender,
    ]);
    // One fetch per level, never the fourth level; the values on OVERRIDES are not fetched.
    expect(count($fetched))->toBeLessThanOrEqual(PositionResolver::MAX_DEPTH)
        ->and(array_merge(...$fetched))->not->toContain('Q172964')->not->toContain('Q3522468');
});

it('maps winger and inverted winger to midfielder through OVERRIDES, never fetching them (owner decision, #19)', function (string $qid) {
    $fetched = [];
    $resolver = new PositionResolver(function (array $qids) use (&$fetched): array {
        $fetched[] = $qids;

        return array_intersect_key(recordedWikidataItems(), array_flip($qids));
    });

    expect($resolver->resolve([$qid]))->toBe([$qid => Position::Midfielder])
        ->and(PositionResolver::OVERRIDES[$qid] ?? null)->toBe(Position::Midfielder)
        ->and($fetched)->toBe([]);
})->with([
    'winger, "sports position", P279 attacker (Q3446915)' => ['Q1369558'],
    'inverted winger, "association football position", P279 the ice hockey winger (Q2827965)' => ['Q21707087'],
    'winger, "association football position", P279 forward (Q280658)' => ['Q11681748'],
]);

it('maps right and left winger to midfielder through the walk, which reaches winger (Q11681748) before forward (owner decision, #19)', function (string $qid) {
    $resolver = new PositionResolver(fn (array $qids): array => array_intersect_key(recordedWikidataItems(), array_flip($qids)));

    expect(recordedWikidataItem($qid)['claims']['P279'][0]['mainsnak']['datavalue']['value']['id'])->toBe('Q11681748')
        ->and($resolver->resolve([$qid]))->toBe([$qid => Position::Midfielder]);
})->with([
    'right winger' => ['Q114358150'],
    'left winger' => ['Q114358158'],
]);

it('counts only WALK_OVERRIDES as groups on the way up, each also on OVERRIDES', function () {
    expect(PositionResolver::WALK_OVERRIDES)->toBe(['Q11681748']);
    foreach (PositionResolver::WALK_OVERRIDES as $qid) {
        expect(PositionResolver::OVERRIDES)->toHaveKey($qid);
    }
    // The ice hockey winger reaches winger (Q1369558, midfielder on OVERRIDES) and the ice hockey forward (Q543457),
    // then attacker (Q3446915, forward on OVERRIDES): neither is on WALK_OVERRIDES, so it stays unmapped.
    $resolver = new PositionResolver(fn (array $qids): array => array_intersect_key(recordedWikidataItems(), array_flip($qids)));
    expect($resolver->resolve(['Q2827965']))->toBe(['Q2827965' => null]);
});

it('keeps the ice hockey winger and forward off OVERRIDES', function () {
    expect(PositionResolver::OVERRIDES)->not->toHaveKey('Q2827965')
        ->not->toHaveKey('Q543457');
});

it('leaves a position null when two groups are reached at the same depth', function () {
    $items = [
        'Q1' => ['claims' => ['P279' => [subclassOf('Q336286'), subclassOf('Q193592')]]],
        'Q2' => ['claims' => ['P279' => [subclassOf('Q336286')]]],
        'Q3' => ['claims' => ['P279' => [subclassOf('Q2'), subclassOf('Q193592')]]],
    ];
    $resolver = new PositionResolver(fn (array $qids): array => array_intersect_key($items, array_flip($qids)));

    // Q3 reaches midfielder at depth 1 and defender only at depth 2: the nearer one wins.
    expect($resolver->resolve(['Q1', 'Q3']))->toBe(['Q1' => null, 'Q3' => Position::Midfielder]);
});

it('stops at three levels', function () {
    $items = [
        'Q1' => ['claims' => ['P279' => [subclassOf('Q2')]]],
        'Q2' => ['claims' => ['P279' => [subclassOf('Q3')]]],
        'Q3' => ['claims' => ['P279' => [subclassOf('Q4')]]],
        'Q4' => ['claims' => ['P279' => [subclassOf('Q201330')]]],
    ];
    $resolver = new PositionResolver(fn (array $qids): array => array_intersect_key($items, array_flip($qids)));

    // Q1 -> Q2 -> Q3 -> Q4 -> goalkeeper is four levels up, Q2 -> Q3 -> Q4 -> goalkeeper three.
    expect($resolver->resolve(['Q1', 'Q2']))->toBe(['Q1' => null, 'Q2' => Position::Goalkeeper]);
});

/** @return array<string, mixed> a P279 statement */
function subclassOf(string $qid): array
{
    return [
        'rank' => 'normal',
        'mainsnak' => ['snaktype' => 'value', 'datavalue' => ['type' => 'wikibase-entityid', 'value' => ['id' => $qid]]],
    ];
}
