<?php

use App\Catalogue\Fetch\PositionResolver;
use App\Catalogue\Fetch\TeamClassifier;
use App\Enums\Position;
use App\Enums\TeamGender;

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

it('gives a senior national team the gender of its P2094, and no youth, Olympic or disability team any', function (string $qid, ?TeamGender $expected) {
    expect(TeamClassifier::genderOf(recordedWikidataItem($qid)))->toBe($expected);
})->with([
    'England men\'s national team (P2094 men\'s association football)' => ['Q47762', TeamGender::Men],
    'Portugal men\'s national team' => ['Q267245', TeamGender::Men],
    'England women\'s national team (P2094 women\'s association football)' => ['Q204204', TeamGender::Women],
    'Spain women\'s national team' => ['Q847623', TeamGender::Women],
    'England under-21 (P2094 under-21)' => ['Q204238', null],
    'Italy under-21 (same P31 as a senior team, P2094 under-21)' => ['Q922698', null],
    'England women\'s under-19' => ['Q5378067', null],
    'Great Britain women\'s Olympic team' => ['Q918209', null],
    'Northern Ireland national Junior football team (no P2094)' => ['Q16842384', null],
    'Manchester United (a club)' => ['Q18656', null],
]);

it('gives no gender for a P2094 that is both, unknown, or only deprecated, and ignores a deprecated one beside a good one', function () {
    $team = fn (array $statements) => [
        'claims' => [
            'P31' => [subclassOf('Q135408445')],
            'P2094' => $statements,
        ],
    ];
    $men = subclassOf('Q31930761');
    $women = subclassOf('Q606060');
    $deprecated = [...subclassOf('Q606060'), 'rank' => 'deprecated'];

    expect(TeamClassifier::genderOf($team([$men])))->toBe(TeamGender::Men)
        ->and(TeamClassifier::genderOf($team([$men, $deprecated])))->toBe(TeamGender::Men)
        ->and(TeamClassifier::genderOf($team([$men, $women])))->toBeNull()
        ->and(TeamClassifier::genderOf($team([$men, subclassOf('Q44417630')])))->toBeNull()
        ->and(TeamClassifier::genderOf($team([$deprecated])))->toBeNull()
        ->and(TeamClassifier::genderOf($team([])))->toBeNull();
});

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

it('takes the reviewed senior teams that have no P2094 on Wikidata: Guam men, Somalia women', function () {
    $team = fn (string $qid, array $claims = []) => ['id' => $qid, 'claims' => ['P31' => [subclassOf('Q135408445')], ...$claims]];

    expect(TeamClassifier::genderOf($team('Q270203')))->toBe(TeamGender::Men)
        ->and(TeamClassifier::genderOf($team('Q136684236')))->toBe(TeamGender::Women)
        ->and(TeamClassifier::genderOf($team('Q99999999')))->toBeNull()
        // A P2094 on Wikidata decides: the reviewed list is only for items without one.
        ->and(TeamClassifier::genderOf($team('Q270203', ['P2094' => [subclassOf('Q44417630')]])))->toBeNull();
});

/** @return array<string, mixed> a team item with P31 classes and, per property, the items it links to */
function teamItemOf(string $qid, array $classes, array $links = []): array
{
    $claims = ['P31' => array_map(subclassOf(...), $classes)];
    foreach ($links as $property => $targets) {
        $claims[$property] = array_map(subclassOf(...), $targets);
    }

    return ['id' => $qid, 'claims' => $claims];
}

it('knows the first-team item of a club: a men\'s association football team that is no women\'s team', function () {
    expect(TeamClassifier::isFirstTeam(teamItemOf('Q97905919', ['Q103229495'], ['P361' => ['Q15789']])))->toBeTrue()
        ->and(TeamClassifier::isFirstTeam(teamItemOf('Q97927363', ['Q15944511', 'Q103229495'], ['P361' => ['Q155186']])))->toBeTrue()
        // A club that is also a men's team (Manchester United, AC Milan) is the club, not the first team of one.
        ->and(TeamClassifier::isFirstTeam(teamItemOf('Q1543', ['Q476028', 'Q103229495'])))->toBeTrue()
        ->and(TeamClassifier::isFirstTeam(teamItemOf('Q540384', ['Q28140340'], ['P361' => ['Q15789']])))->toBeFalse()
        ->and(TeamClassifier::isFirstTeam(teamItemOf('Q757320', ['Q476028', 'Q103229495', 'Q28140340'])))->toBeFalse()
        ->and(TeamClassifier::isFirstTeam(teamItemOf('Q221602', ['Q476028'], ['P361' => ['Q2363882']])))->toBeFalse();
});

it('names the clubs a first team is part of: P361 and P749, no deprecated one, each once, and the reviewed ones', function () {
    $deprecated = [...subclassOf('Q3'), 'rank' => 'deprecated'];

    expect(TeamClassifier::parentLinks(teamItemOf('Q97905919', ['Q103229495'], ['P361' => ['Q15789']])))->toBe(['Q15789'])
        ->and(TeamClassifier::parentLinks(teamItemOf('Q97905884', ['Q103229495'], ['P749' => ['Q105254']])))->toBe(['Q105254'])
        ->and(TeamClassifier::parentLinks(teamItemOf('Q97906010', ['Q103229495'], ['P361' => ['Q101859', 'Q19964966', 'Q101859']])))->toBe(['Q101859', 'Q19964966'])
        ->and(TeamClassifier::parentLinks(['id' => 'Q1', 'claims' => ['P31' => [subclassOf('Q103229495')], 'P361' => [$deprecated]]]))->toBe([])
        // No link on Wikidata: the reviewed FIRST_TEAMS decide.
        ->and(TeamClassifier::parentLinks(teamItemOf('Q97905916', ['Q103229495'])))->toBe(['Q15755'])
        ->and(TeamClassifier::parentLinks(teamItemOf('Q97927360', ['Q103229495'])))->toBe(['Q141971'])
        ->and(TeamClassifier::parentLinks(teamItemOf('Q99999999', ['Q103229495'])))->toBe([])
        // A women's section or a club that is no first team has no parent here, whatever it is part of.
        ->and(TeamClassifier::parentLinks(teamItemOf('Q540384', ['Q28140340'], ['P361' => ['Q15789']])))->toBe([])
        ->and(TeamClassifier::parentLinks(teamItemOf('Q221602', ['Q476028'], ['P361' => ['Q2363882']])))->toBe([]);
    foreach (TeamClassifier::FIRST_TEAMS as $team => $club) {
        expect(TeamClassifier::FIRST_TEAMS)->not->toHaveKey($club, "{$team} -> {$club}")
            ->and(TeamClassifier::SECTIONS)->not->toHaveKey($team);
    }
});

it('takes a club as the parent of a first team, never a multi-sports club, a women\'s club or an excluded team', function (array $classes, array $links, bool $expected) {
    $parent = teamItemOf('Q15789', $classes, ['P641' => ['Q2736'], ...$links]);

    expect(TeamClassifier::isParentClub('Q15789', $parent))->toBe($expected);
})->with([
    'Bayern Munich (sports club, association football club)' => [['Q847017', 'Q476028'], [], true],
    'Chelsea (only men\'s association football team)' => [['Q103229495'], [], true],
    'APOEL Nicosia (only multi-sports club, P641 association football)' => [['Q13580678'], [], false],
    'SC Eltersdorf (only sports club, P641 association football)' => [['Q847017'], [], true],
    'a team of no football class' => [['Q10517054'], [], false],
    'a women\'s association football club' => [['Q51481377'], [], false],
    'a club that is a reserve team' => [['Q476028', 'Q2412834'], [], false],
]);

it('keeps the reserve teams that Wikidata calls a first men\'s team on the exclusion list, so no first-team rule moves them to a club', function () {
    // Label "... II", description "first men's soccer team", P361 the first team's club (2026-12-02).
    foreach (['Q17521353' => 'Arminia Bielefeld II', 'Q18127493' => 'SSV Jahn Regensburg II', 'Q28065693' => 'Hansa Rostock II', 'Q51804971' => 'Energie Cottbus II'] as $qid => $label) {
        expect(TeamClassifier::EXCLUDED_TEAMS)->toHaveKey($qid)
            ->and(TeamClassifier::EXCLUDED_TEAMS[$qid])->toBe($label)
            ->and(TeamClassifier::classify($qid, teamItemOf($qid, ['Q103229495'], ['P361' => ['Q105844']])))->toBe(TeamClassifier::EXCLUDED);
    }
});
