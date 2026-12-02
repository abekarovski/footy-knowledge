<?php

use App\Catalogue\Identity\IdentityResolver;
use App\Catalogue\Identity\NameForms;
use App\Catalogue\Identity\Resolution;
use App\Support\TextNormalizer;

/*
 * IdentityResolver on small inline data: no database, no HTTP, no files.
 */

/** @return list<array{qid: string, names: list<string>}> */
function identityNameRows(): array
{
    return [
        ['qid' => 'Q10', 'names' => ['Ilkay Gündoğan', 'Gündoğan']],
        ['qid' => 'Q11', 'names' => ['Niclas Füllkrug', 'Füllkrug']],
        ['qid' => 'Q12', 'names' => ['Saleh Al-Shehri']],
        ['qid' => 'Q13', 'names' => ['Cho Gue-sung', 'Gue-sung Cho']],
        ['qid' => 'Q14', 'names' => ['Thomas Müller']],
        ['qid' => 'Q15', 'names' => ['Gerd Müller']],
        ['qid' => 'Q16', 'names' => ['Lionel Messi']],
        ['qid' => 'Q17', 'names' => ['Lionel Scaloni']],
        ['qid' => 'Q99', 'names' => ['Somebody Else']],
    ];
}

function identityResolver(): IdentityResolver
{
    return IdentityResolver::fromRows(identityNameRows());
}

it('folds names the way TextNormalizer does before it compares them', function () {
    expect(TextNormalizer::norm('Gündoğan'))->toBe('gundogan')
        ->and(TextNormalizer::norm('GUENDOGAN'))->toBe('guendogan')
        ->and(TextNormalizer::norm('Füllkrug'))->toBe('fullkrug')
        ->and(TextNormalizer::norm('FUELLKRUG'))->toBe('fuellkrug')
        ->and(TextNormalizer::norm('Al-Shehri'))->toBe('al shehri')
        ->and(TextNormalizer::norm('SALEH ALSHEHRI'))->toBe('saleh alshehri')
        ->and(TextNormalizer::norm('Cho Gue-sung'))->toBe('cho gue sung')
        ->and(TextNormalizer::norm('CHO Guesung'))->toBe('cho guesung');

    expect(NameForms::exact('GUENDOGAN'))->not->toBe(NameForms::exact('Gündoğan'))
        ->and(NameForms::squashed('GUENDOGAN'))->toBe(NameForms::squashed('Gündoğan'))
        ->and(NameForms::squashed('FUELLKRUG'))->toBe(NameForms::squashed('Füllkrug'))
        ->and(NameForms::squashed('SALEH ALSHEHRI'))->toBe(NameForms::squashed('Saleh Al-Shehri'))
        ->and(NameForms::squashed('CHO Guesung'))->toBe(NameForms::squashed('Cho Gue-sung'))
        ->and(NameForms::tokens('Cho Gue-sung'))->toBe(['cho', 'gue', 'sung'])
        ->and(NameForms::tokens(' - '))->toBe([]);
});

it('folds ue, oe and ae and drops a leading or trailing FC, AFC or CF token', function () {
    expect(NameForms::squashed('Mueller'))->toBe(NameForms::squashed('Müller'))
        ->and(NameForms::squashed('Schoenfeld'))->toBe(NameForms::squashed('Schonfeld'))
        ->and(NameForms::squashed('Baecker'))->toBe(NameForms::squashed('Backer'))
        ->and(NameForms::withoutClubAffix('Arsenal FC'))->toBe('arsenal')
        ->and(NameForms::withoutClubAffix('AFC Bournemouth'))->toBe('bournemouth')
        ->and(NameForms::withoutClubAffix('Valencia CF'))->toBe('valencia')
        ->and(NameForms::withoutClubAffix('FC'))->toBe('fc')
        ->and(NameForms::withoutClubAffix('Fiorentina'))->toBe('fiorentina');
});

it('tests whether the source tokens are a subset of the candidate tokens', function () {
    expect(NameForms::isSubset('Messi', 'Lionel Messi'))->toBeTrue()
        ->and(NameForms::isSubset('Messi Lionel', 'Lionel Messi'))->toBeTrue()
        ->and(NameForms::isSubset('Messi Jr', 'Lionel Messi'))->toBeFalse()
        ->and(NameForms::isSubset('', 'Lionel Messi'))->toBeFalse();
});

it('resolves each of the four sample pairs to one QID at tier 2', function (string $name, string $qid) {
    $resolution = identityResolver()->resolvePerson('openfootball', 'ref-1', $name, ['Q10', 'Q11', 'Q12', 'Q13', 'Q99']);

    expect($resolution->status)->toBe(Resolution::RESOLVED)
        ->and($resolution->qid)->toBe($qid)
        ->and($resolution->tier)->toBe(2)
        ->and($resolution->reviewRow())->toBeNull();
})->with([
    'Guendogan' => ['GUENDOGAN', 'Q10'],
    'Fuellkrug' => ['FUELLKRUG', 'Q11'],
    'Alshehri' => ['SALEH ALSHEHRI', 'Q12'],
    'Gue-sung' => ['CHO Guesung', 'Q13'],
]);

it('resolves at tier 1 on an exact normalised match', function () {
    $resolution = identityResolver()->resolvePerson('martj42', 'r', 'thomas MÜLLER', ['Q14', 'Q15']);

    expect($resolution->status)->toBe(Resolution::RESOLVED)
        ->and($resolution->qid)->toBe('Q14')
        ->and($resolution->tier)->toBe(1);
});

it('resolves at tier 3 when the source tokens are a subset of the candidate tokens', function () {
    $resolution = identityResolver()->resolvePerson('martj42', 'r', 'Messi', ['Q16', 'Q17']);

    expect($resolution->qid)->toBe('Q16')
        ->and($resolution->tier)->toBe(3);
});

it('only looks at the candidates it is given', function () {
    $resolution = identityResolver()->resolvePerson('martj42', 'r', 'Messi', ['Q17', 'Q99']);

    expect($resolution->status)->toBe(Resolution::UNRESOLVED);
});

it('makes a name ambiguous when two candidates match at the same tier, with a review line', function () {
    $resolution = identityResolver()->resolvePerson('openfootball', 'worldcup.json@abc:2022/x.json#/matches/3/goals1/0', 'Müller', ['Q15', 'Q14'], 'Q183', '2014-07-13');

    expect($resolution->status)->toBe(Resolution::AMBIGUOUS)
        ->and($resolution->qid)->toBeNull()
        ->and($resolution->tier)->toBe(3)
        ->and($resolution->candidates)->toBe(['Q14', 'Q15'])
        ->and($resolution->reviewRow())->toBe([
            'source' => 'openfootball',
            'ref' => 'worldcup.json@abc:2022/x.json#/matches/3/goals1/0',
            'kind' => 'person',
            'name' => 'Müller',
            'team' => 'Q183',
            'date' => '2014-07-13',
            'reason' => 'ambiguous',
            'candidates' => ['Q14', 'Q15'],
        ]);
});

it('stops at the first tier that finds any candidate, even an ambiguous one', function () {
    $rows = [['qid' => 'Q1', 'names' => ['Ali Khan']], ['qid' => 'Q2', 'names' => ['Ali Khan']], ['qid' => 'Q3', 'names' => ['Ali Khan Junior']]];
    $resolution = IdentityResolver::fromRows($rows)->resolvePerson('s', 'r', 'Ali Khan', ['Q1', 'Q2', 'Q3']);

    expect($resolution->status)->toBe(Resolution::AMBIGUOUS)
        ->and($resolution->tier)->toBe(1)
        ->and($resolution->candidates)->toBe(['Q1', 'Q2']);
});

it('leaves a name with no candidate unresolved and lists it for review', function () {
    $resolution = identityResolver()->resolvePerson('martj42', 'results#L5', 'Nobody Atall', ['Q10', 'Q11'], 'Q142', '2022-11-20');

    expect($resolution->status)->toBe(Resolution::UNRESOLVED)
        ->and($resolution->qid)->toBeNull()
        ->and($resolution->reviewRow())->toBe([
            'source' => 'martj42',
            'ref' => 'results#L5',
            'kind' => 'person',
            'name' => 'Nobody Atall',
            'team' => 'Q142',
            'date' => '2022-11-20',
            'reason' => 'unresolved',
            'candidates' => [],
        ]);
});

it('lets an override for the source and ref win over every tier', function () {
    $overrides = [['source' => 'martj42', 'ref' => 'r1', 'qid' => 'Q99', 'evidence' => 'https://example.test/q99']];
    $resolver = IdentityResolver::fromRows(identityNameRows(), $overrides);

    $won = $resolver->resolvePerson('martj42', 'r1', 'Thomas Müller', ['Q14']);
    $other = $resolver->resolvePerson('openfootball', 'r1', 'Thomas Müller', ['Q14']);
    $unresolved = $resolver->resolvePerson('martj42', 'r1', 'Nobody Atall', []);

    expect($won->status)->toBe(Resolution::RESOLVED)
        ->and($won->qid)->toBe('Q99')
        ->and($won->tier)->toBe(0)
        ->and($won->reviewRow())->toBeNull()
        ->and($other->qid)->toBe('Q14')
        ->and($unresolved->qid)->toBe('Q99');
});

it('merges the name rows of one QID', function () {
    $resolver = IdentityResolver::fromRows([['qid' => 'Q1', 'names' => ['Alpha']], ['qid' => 'Q1', 'names' => ['Beta']]]);

    expect($resolver->resolvePerson('s', 'r', 'Beta', ['Q1'])->qid)->toBe('Q1');
});

/** @return list<array<string, mixed>> */
function identityPeople(): array
{
    $spell = fn (string $team, ?string $start, ?string $end) => ['team' => $team, 'start' => $start, 'end' => $end, 'loan' => false, 'league_apps' => null, 'league_goals' => null, 'ref' => 'x', 'retrieved' => '2026-12-01'];

    return [
        ['qid' => 'Q20', 'name' => 'A', 'born' => '1990-05-01', 'nation' => null, 'position' => null, 'spells' => [$spell('Q183', '2010', '2014-07-13'), $spell('Q7156', '2008', null)]],
        ['qid' => 'Q3', 'name' => 'B', 'born' => '1991-05-01', 'nation' => null, 'position' => null, 'spells' => [$spell('Q183', null, '2012')]],
        ['qid' => 'Q21', 'name' => 'C', 'born' => '1990', 'nation' => null, 'position' => null, 'spells' => [$spell('Q183', '2013-03', null)]],
        ['qid' => 'Q22', 'name' => 'D', 'born' => '1990-05-01', 'nation' => null, 'position' => null, 'spells' => [$spell('Q142', '2010', '2020')]],
        ['qid' => 'Q23', 'name' => 'E', 'born' => null, 'nation' => null, 'position' => null, 'spells' => []],
    ];
}

it('lists the people with a spell at the team whose years cover the year', function () {
    expect(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q183', 2011))->toBe(['Q3', 'Q20'])
        ->and(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q183', 2014))->toBe(['Q20', 'Q21'])
        ->and(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q183', 2015))->toBe(['Q21'])
        ->and(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q183', 2009))->toBe(['Q3'])
        ->and(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q999', 2011))->toBe([]);
});

it('filters candidates by the birth date at day precision when the source line has one', function () {
    expect(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q183', 2014, '1990-05-01'))->toBe(['Q20'])
        ->and(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q183', 2014, '1990-05-02'))->toBe([])
        ->and(IdentityResolver::candidatesAtTeam(identityPeople(), 'Q183', 2014, '1990'))->toBe(['Q20', 'Q21']);
});

it('resolves an own goal against the opponent squad', function () {
    $resolver = identityResolver();
    $opponent = ['Q14'];

    expect($resolver->resolvePerson('openfootball', 'r', 'Thomas Müller', $opponent, 'Q183', '2014-07-13')->qid)->toBe('Q14')
        ->and($resolver->resolvePerson('openfootball', 'r', 'Thomas Müller', ['Q16'], 'Q183', '2014-07-13')->status)->toBe(Resolution::UNRESOLVED);
});

it('resolves a club name with and without FC, AFC or CF', function (string $source, string $qid, int $tier) {
    $resolver = IdentityResolver::fromRows([
        ['qid' => 'Q9617', 'names' => ['Arsenal F.C.', 'Arsenal']],
        ['qid' => 'Q18741', 'names' => ['AFC Bournemouth']],
        ['qid' => 'Q8682', 'names' => ['Real Madrid CF']],
        ['qid' => 'Q1', 'names' => ['Tottenham Hotspur']],
    ]);
    $resolution = $resolver->resolveClub('openfootball', 'r', $source, ['Q9617', 'Q18741', 'Q8682', 'Q1'], '2016-01-02');

    expect($resolution->status)->toBe(Resolution::RESOLVED)
        ->and($resolution->qid)->toBe($qid)
        ->and($resolution->tier)->toBe($tier)
        ->and($resolution->kind)->toBe('club');
})->with([
    'with FC' => ['Arsenal FC', 'Q9617', 2],
    'without FC' => ['Arsenal', 'Q9617', 1],
    'AFC dropped from the candidate' => ['Bournemouth', 'Q18741', 3],
    'CF dropped from the source' => ['Real Madrid', 'Q8682', 3],
    'AFC dropped from the source' => ['AFC Tottenham Hotspur', 'Q1', 3],
]);

it('meets "Arsenal FC" and "Arsenal" on one club when each file spells it differently', function () {
    $resolver = IdentityResolver::fromRows([['qid' => 'Q9617', 'names' => ['Arsenal']]]);

    expect($resolver->resolveClub('openfootball', 'a', 'Arsenal FC', ['Q9617'])->qid)->toBe('Q9617')
        ->and($resolver->resolveClub('openfootball', 'b', 'Arsenal', ['Q9617'])->qid)->toBe('Q9617');
});

it('makes a club ambiguous or unresolved and lists it', function () {
    $resolver = IdentityResolver::fromRows([['qid' => 'Q1', 'names' => ['Real Union FC']], ['qid' => 'Q2', 'names' => ['FC Real Union']]]);

    $ambiguous = $resolver->resolveClub('openfootball', 'r1', 'Real Union', ['Q1', 'Q2'], '2020-01-01');
    $unresolved = $resolver->resolveClub('openfootball', 'r2', 'Nope', ['Q1', 'Q2'], '2020-01-01');

    expect($ambiguous->status)->toBe(Resolution::AMBIGUOUS)
        ->and($ambiguous->tier)->toBe(3)
        ->and($ambiguous->reviewRow()['kind'])->toBe('club')
        ->and($ambiguous->reviewRow()['candidates'])->toBe(['Q1', 'Q2'])
        ->and($unresolved->status)->toBe(Resolution::UNRESOLVED)
        ->and($unresolved->reviewRow()['reason'])->toBe('unresolved');
});

/** @return list<array<string, mixed>> */
function identityTeams(): array
{
    return [
        ['qid' => 'Q43310', 'name' => 'Germany national football team', 'nation' => 'Q183', 'gender' => 'men'],
        ['qid' => 'Q154408', 'name' => 'Germany women\'s national football team', 'nation' => 'Q183', 'gender' => 'women'],
        ['qid' => 'Q79904', 'name' => 'Brazil national football team', 'nation' => 'Q155', 'gender' => 'men'],
        ['qid' => 'Q43966', 'name' => 'Padania national football team', 'nation' => null, 'gender' => 'men'],
        ['qid' => 'Q1', 'name' => 'Ireland national football team', 'nation' => 'Q27', 'gender' => 'men'],
        ['qid' => 'Q2', 'name' => 'Ireland national football team (1882-1950)', 'nation' => null, 'gender' => 'men'],
    ];
}

function identityNationalResolver(): IdentityResolver
{
    $names = [
        ['qid' => 'Q43310', 'names' => ['Germany national football team', 'DFB-Elf']],
        ['qid' => 'Q154408', 'names' => ['Germany women\'s national football team', 'Frauen']],
        ['qid' => 'Q43966', 'names' => ['Padania national football team', 'Padania']],
        ['qid' => 'Q1', 'names' => ['Ireland national football team', 'Republic of Ireland']],
        ['qid' => 'Q2', 'names' => ['Ireland national football team (1882-1950)', 'Ireland']],
    ];
    $teamNames = [
        ['team' => 'Q43310', 'name' => 'West Germany', 'from' => '1949-05-23', 'to' => '1990-10-03', 'ref' => 'a b', 'retrieved' => '2026-12-01'],
        ['team' => 'Q154408', 'name' => 'West Germany', 'from' => '1949-05-23', 'to' => '1990-10-03', 'ref' => 'a b', 'retrieved' => '2026-12-01'],
        ['team' => 'Q79904', 'name' => 'Brasil', 'from' => '1900', 'to' => '1950', 'ref' => 'c', 'retrieved' => '2026-12-01'],
        ['team' => 'Q43310', 'name' => 'Open Name', 'from' => null, 'to' => '1920-02', 'ref' => 'd', 'retrieved' => '2026-12-01'],
    ];

    return IdentityResolver::fromRows($names)->withNationalTeams(identityTeams(), ['Q183' => 'Germany', 'Q155' => 'Brazil', 'Q27' => 'Ireland'], $teamNames);
}

it('resolves a country to the men\'s national team by its nation name', function () {
    $resolution = identityNationalResolver()->resolveNationalTeam('martj42', 'r', 'Germany', '2022-11-23');

    expect($resolution->status)->toBe(Resolution::RESOLVED)
        ->and($resolution->qid)->toBe('Q43310')
        ->and($resolution->tier)->toBe(1)
        ->and($resolution->kind)->toBe('national_team');
});

it('resolves West Germany in 1954 through the team name valid on the match date', function () {
    $resolver = identityNationalResolver();

    expect($resolver->resolveNationalTeam('openfootball', 'r', 'West Germany', '1954-07-04')->qid)->toBe('Q43310')
        ->and($resolver->resolveNationalTeam('openfootball', 'r', 'West Germany', '1949-05-23')->qid)->toBe('Q43310')
        ->and($resolver->resolveNationalTeam('openfootball', 'r', 'West Germany', '1990-10-03')->qid)->toBe('Q43310')
        ->and($resolver->resolveNationalTeam('openfootball', 'r', 'West Germany', '1949-05-22')->status)->toBe(Resolution::UNRESOLVED)
        ->and($resolver->resolveNationalTeam('openfootball', 'r', 'West Germany', '1990-10-04')->status)->toBe(Resolution::UNRESOLVED)
        ->and($resolver->resolveNationalTeam('openfootball', 'r', 'West Germany', null)->status)->toBe(Resolution::UNRESOLVED);
});

it('lets a year or month precision range cover that whole year or month', function () {
    $resolver = identityNationalResolver();

    expect($resolver->resolveNationalTeam('martj42', 'r', 'Brasil', '1900-01-01')->qid)->toBe('Q79904')
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Brasil', '1950-12-31')->qid)->toBe('Q79904')
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Brasil', '1951-01-01')->status)->toBe(Resolution::UNRESOLVED)
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Brasil', '1899-12-31')->status)->toBe(Resolution::UNRESOLVED)
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Open Name', '1920-02-29')->qid)->toBe('Q43310')
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Open Name', '1920-03-01')->status)->toBe(Resolution::UNRESOLVED);
});

it('resolves a country through the team label or alias and never to a women\'s team', function () {
    $resolver = identityNationalResolver();

    expect($resolver->resolveNationalTeam('martj42', 'r', 'DFB-Elf', '2000-01-01')->qid)->toBe('Q43310')
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Frauen', '2000-01-01')->status)->toBe(Resolution::UNRESOLVED)
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Germany women\'s national football team', '2000-01-01')->status)->toBe(Resolution::UNRESOLVED);
});

it('resolves a non-FIFA side with a senior national team item and no nation', function () {
    $resolution = identityNationalResolver()->resolveNationalTeam('martj42', 'r', 'Padania', '2009-06-01');

    expect($resolution->qid)->toBe('Q43966');
});

it('makes a country that names more than one team ambiguous, and lists it', function () {
    // Neither team's nation is labelled "Ireland" here, so nothing tells the two teams apart.
    $resolver = IdentityResolver::fromRows([
        ['qid' => 'Q1', 'names' => ['Ireland national football team', 'Ireland']],
        ['qid' => 'Q2', 'names' => ['Ireland national football team (1882-1950)', 'Ireland']],
    ])->withNationalTeams(identityTeams(), ['Q27' => 'Eire'], []);
    $resolution = $resolver->resolveNationalTeam('martj42', 'results#L9', 'Ireland', '1930-03-01');

    expect($resolution->status)->toBe(Resolution::AMBIGUOUS)
        ->and($resolution->reviewRow())->toBe([
            'source' => 'martj42',
            'ref' => 'results#L9',
            'kind' => 'national_team',
            'name' => 'Ireland',
            'team' => null,
            'date' => '1930-03-01',
            'reason' => 'ambiguous',
            'candidates' => ['Q1', 'Q2'],
        ]);
});

it('counts a team reached by two routes once', function () {
    // "Germany" is both the nation name and, in the names list, an alias of the same team.
    $resolver = IdentityResolver::fromRows([['qid' => 'Q43310', 'names' => ['Germany']]])
        ->withNationalTeams(identityTeams(), ['Q183' => 'Germany'], []);

    expect($resolver->resolveNationalTeam('martj42', 'r', 'Germany', '2000-01-01')->qid)->toBe('Q43310');
});

it('leaves an unknown country unresolved and honours an override for it', function () {
    $overrides = [['source' => 'martj42', 'ref' => 'r9', 'qid' => 'Q43966', 'evidence' => 'https://example.test/x']];
    $resolver = identityNationalResolver()->withOverrides($overrides);

    expect($resolver->resolveNationalTeam('martj42', 'r', 'Atlantis', '2000-01-01')->reviewRow()['reason'])->toBe('unresolved')
        ->and($resolver->resolveNationalTeam('martj42', 'r9', 'Atlantis', '2000-01-01')->qid)->toBe('Q43966');
});

it('derives the country forms of a team name: without the team phrase, a leading "the" and "Republic of"', function (string $name, array $forms) {
    expect(NameForms::countryForms($name))->toBe($forms);
})->with([
    'men\'s national football team' => ['China men\'s national football team', ['China men\'s national football team', 'China']],
    'national soccer team' => ['USA men\'s national soccer team', ['USA men\'s national soccer team', 'USA']],
    'national association football team' => ['Netherlands national association football team', ['Netherlands national association football team', 'Netherlands']],
    'official association football team' => ['Jersey official association football team', ['Jersey official association football team', 'Jersey']],
    'autonomous football team' => ['Andalusia autonomous football team', ['Andalusia autonomous football team', 'Andalusia']],
    'regional football team' => ['Basque Country regional football team', ['Basque Country regional football team', 'Basque Country']],
    'a trailing range' => ['Ireland national football team (1882-1950)', ['Ireland national football team (1882-1950)', 'Ireland']],
    'a leading the' => ['The Gambia men\'s national football team', ['The Gambia men\'s national football team', 'The Gambia', 'Gambia']],
    'a nation alias' => ['Republic of Türkiye', ['Republic of Türkiye', 'Türkiye']],
    'a name that is no team phrase' => ['Padania', ['Padania']],
    'the FLN team has no country form' => ['FLN football team', ['FLN football team']],
]);

/** @return array{list<array<string, mixed>>, array<string, string>, list<array{qid: string, names: list<string>}>} */
function countryFormFixtures(): array
{
    $teams = [
        ['qid' => 'Q483856', 'name' => 'Turkey men\'s national football team', 'nation' => 'Q43', 'gender' => 'men'],
        ['qid' => 'Q164134', 'name' => 'United States men\'s national soccer team', 'nation' => 'Q30', 'gender' => 'men'],
        ['qid' => 'Q181903', 'name' => 'Algeria men\'s national football team', 'nation' => 'Q262', 'gender' => 'men'],
        ['qid' => 'Q1413794', 'name' => 'FLN football team', 'nation' => 'Q262', 'gender' => 'men'],
        ['qid' => 'Q330039', 'name' => 'Cape Verde men\'s national football team', 'nation' => 'Q1011', 'gender' => 'men'],
        ['qid' => 'Q635433', 'name' => 'Jersey official association football team', 'nation' => null, 'gender' => 'men'],
    ];
    $nations = ['Q43' => 'Turkey', 'Q30' => 'United States', 'Q262' => 'Algeria', 'Q1011' => 'Cape Verde'];
    $names = [
        ['qid' => 'Q483856', 'names' => ['Turkey men\'s national football team', 'Turkish national football team', 'Republic of Türkiye']],
        ['qid' => 'Q164134', 'names' => ['United States men\'s national soccer team', 'USA men\'s national soccer team', 'the USA']],
        ['qid' => 'Q181903', 'names' => ['Algeria men\'s national football team']],
        ['qid' => 'Q1413794', 'names' => ['FLN football team']],
        ['qid' => 'Q330039', 'names' => ['Cape Verde men\'s national football team', 'Republic of Cabo Verde']],
        ['qid' => 'Q635433', 'names' => ['Jersey official association football team']],
    ];

    return [$teams, $nations, $names];
}

it('resolves the country forms systemic names carry: USA, Türkiye, Cabo Verde, Jersey', function (string $source, string $qid) {
    [$teams, $nations, $names] = countryFormFixtures();
    $resolver = IdentityResolver::fromRows($names)->withNationalTeams($teams, $nations, []);
    $resolution = $resolver->resolveNationalTeam('openfootball', 'r', $source, '2022-11-21');

    expect($resolution->status)->toBe(Resolution::RESOLVED)
        ->and($resolution->qid)->toBe($qid)
        ->and($resolution->tier)->toBe(1);
})->with([
    'USA' => ['USA', 'Q164134'],
    'Türkiye' => ['Türkiye', 'Q483856'],
    'Turkey' => ['Turkey', 'Q483856'],
    'Cabo Verde' => ['Cabo Verde', 'Q330039'],
    'Jersey' => ['Jersey', 'Q635433'],
]);

it('lets the names of a team win over the name of its nation, so Algeria is not ambiguous with the FLN team', function () {
    [$teams, $nations, $names] = countryFormFixtures();
    $resolver = IdentityResolver::fromRows($names)->withNationalTeams($teams, $nations, []);

    $algeria = $resolver->resolveNationalTeam('martj42', 'r', 'Algeria', '1990-01-01');

    expect($algeria->status)->toBe(Resolution::RESOLVED)
        ->and($algeria->qid)->toBe('Q181903')
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'FLN football team', '1960-01-01')->qid)->toBe('Q1413794');
});

it('falls back to the nation name when no team has the name itself', function () {
    $resolver = IdentityResolver::fromRows([['qid' => 'Q1', 'names' => ['Burkina men\'s national football team']]])
        ->withNationalTeams([['qid' => 'Q1', 'name' => 'Burkina men\'s national football team', 'nation' => 'Q965', 'gender' => 'men']], ['Q965' => 'Burkina Faso'], []);

    expect($resolver->resolveNationalTeam('martj42', 'r', 'Burkina Faso', '2000-01-01')->qid)->toBe('Q1')
        ->and($resolver->resolveNationalTeam('martj42', 'r', 'Burkina Faso', '2000-01-01')->tier)->toBe(1);
});

it('lets a dated name of a team replace its always valid one, so Ireland follows the date', function () {
    $teams = [
        ['qid' => 'Q163547', 'name' => 'Republic of Ireland men\'s national association football team', 'nation' => 'Q27', 'gender' => 'men'],
        ['qid' => 'Q1516237', 'name' => 'Ireland national football team', 'nation' => 'Q22890', 'gender' => 'men'],
    ];
    $names = [
        ['qid' => 'Q163547', 'names' => ['Republic of Ireland men\'s national association football team', 'Ireland National Football Team']],
        ['qid' => 'Q1516237', 'names' => ['Ireland national football team']],
    ];
    $dated = [
        ['team' => 'Q163547', 'name' => 'Ireland', 'from' => '1924', 'to' => null, 'ref' => 'a', 'retrieved' => '2026-12-02'],
        ['team' => 'Q1516237', 'name' => 'Ireland', 'from' => '1882', 'to' => '1921', 'ref' => 'b', 'retrieved' => '2026-12-02'],
    ];
    $resolver = IdentityResolver::fromRows($names)->withNationalTeams($teams, ['Q27' => 'Ireland', 'Q22890' => 'Ireland'], $dated);

    expect($resolver->resolveNationalTeam('openfootball', 'r', 'Ireland', '1990-06-11')->qid)->toBe('Q163547')
        ->and($resolver->resolveNationalTeam('openfootball', 'r', 'Ireland', '1910-02-14')->qid)->toBe('Q1516237')
        ->and($resolver->resolveNationalTeam('openfootball', 'r', 'Republic of Ireland', '1990-06-11')->qid)->toBe('Q163547');

    // Without the dated rows both teams carry the name for ever.
    $undated = IdentityResolver::fromRows($names)->withNationalTeams($teams, ['Q27' => 'Ireland', 'Q22890' => 'Ireland'], []);
    expect($undated->resolveNationalTeam('openfootball', 'r', 'Ireland', '1990-06-11')->status)->toBe(Resolution::AMBIGUOUS);
});

/** @return list<array{qid: string, names: list<string>}> */
function looseClubNames(): array
{
    return [
        ['qid' => 'Q1', 'names' => ['Borussia Mönchengladbach', 'Gladbach']],
        ['qid' => 'Q2', 'names' => ['Borussia Dortmund', 'BVB']],
        ['qid' => 'Q3', 'names' => ['FC Girondins de Bordeaux']],
        ['qid' => 'Q4', 'names' => ['RC Deportivo de La Coruña']],
        ['qid' => 'Q5', 'names' => ['Sociedad Deportiva Huesca', 'Huesca']],
        ['qid' => 'Q6', 'names' => ['Stade Rennais F.C.', 'Stade Rennais']],
        ['qid' => 'Q7', 'names' => ['FC St. Pauli', 'St. Pauli']],
        ['qid' => 'Q8', 'names' => ['A']],
        ['qid' => 'Q9', 'names' => ['FC Kairat', 'Kairat Almaty']],
        ['qid' => 'Q10', 'names' => ['FC Rostov']],
        ['qid' => 'Q11', 'names' => ['Newcastle United F.C.']],
    ];
}

it('resolves abbreviations and extra tokens only in a loose set: a prefix of a token, tokens left out, tokens added', function (string $source, ?string $qid, ?int $tier) {
    $resolver = IdentityResolver::fromRows(looseClubNames());
    $candidates = ['Q1', 'Q2', 'Q3', 'Q4', 'Q5', 'Q6', 'Q7', 'Q8', 'Q9', 'Q10', 'Q11'];

    $strict = $resolver->resolveClub('openfootball', 'r', $source, $candidates, '2016-01-02');
    $loose = $resolver->resolveClub('openfootball', 'r', $source, $candidates, '2016-01-02', true);

    expect($strict->status)->toBe(Resolution::UNRESOLVED)
        ->and($loose->qid)->toBe($qid)
        ->and($loose->tier)->toBe($tier);
})->with([
    'Bor. is a prefix of Borussia' => ['Bor. Mönchengladbach', 'Q1', 4],
    'de left out' => ['Girondins Bordeaux', 'Q3', 4],
    'de and the accent' => ['Deportivo La Coruna', 'Q4', 4],
    'a legal form dropped' => ['SD Huesca', 'Q5', 4],
    'a year and FC added' => ['Stade Rennais FC 1901', 'Q6', 5],
    'FC St. Pauli 1910' => ['FC St. Pauli 1910', 'Q7', 5],
    'FK for FC' => ['FK Kairat', 'Q9', 4],
    'FK and a year' => ['FK Rostov 2010', 'Q10', 5],
    'Utd is United' => ['Newcastle Utd', 'Q11', 4],
]);

it('keeps a loose match ambiguous when two clubs of the set carry the tokens, and never matches on a one letter name', function () {
    $resolver = IdentityResolver::fromRows(looseClubNames());
    $candidates = ['Q1', 'Q2', 'Q8'];

    $ambiguous = $resolver->resolveClub('openfootball', 'r', 'Borussia', $candidates, '2016-01-02', true);
    $single = $resolver->resolveClub('openfootball', 'r', 'A Team', $candidates, '2016-01-02', true);

    expect($ambiguous->status)->toBe(Resolution::AMBIGUOUS)
        ->and($ambiguous->candidates)->toBe(['Q1', 'Q2'])
        ->and($ambiguous->tier)->toBe(4)
        ->and($single->status)->toBe(Resolution::UNRESOLVED);
});

it('settles two teams that both list the name as their own on the one whose nation carries the name: Russia is not the Russian Empire team', function () {
    $teams = [
        ['qid' => 'Q726080', 'name' => 'Russia men\'s national football team', 'nation' => 'Q159', 'gender' => 'men'],
        ['qid' => 'Q1253316', 'name' => 'Russian Empire national football team', 'nation' => 'Q34266', 'gender' => 'men'],
    ];
    $names = [
        ['qid' => 'Q726080', 'names' => ['Russia men\'s national football team', 'Russia', 'Russian Federation']],
        ['qid' => 'Q1253316', 'names' => ['Russian Empire national football team', 'Russia', 'Rossia']],
    ];
    $resolver = IdentityResolver::fromRows($names)->withNationalTeams($teams, ['Q159' => 'Russia', 'Q34266' => 'Russian Empire'], []);

    $russia = $resolver->resolveNationalTeam('openfootball', 'r', 'Russia', '1996-06-11');
    $rossia = $resolver->resolveNationalTeam('openfootball', 'r', 'Rossia', '1912-06-30');

    expect($russia->status)->toBe(Resolution::RESOLVED)
        ->and($russia->qid)->toBe('Q726080')
        ->and($rossia->qid)->toBe('Q1253316');
});

it('keeps two teams ambiguous when both or neither have a nation that carries the name', function () {
    $teams = [
        ['qid' => 'Q1', 'name' => 'Aland men\'s national football team', 'nation' => 'Q10', 'gender' => 'men'],
        ['qid' => 'Q2', 'name' => 'Aland islands football team', 'nation' => 'Q11', 'gender' => 'men'],
    ];
    $names = [
        ['qid' => 'Q1', 'names' => ['Aland men\'s national football team', 'Aland']],
        ['qid' => 'Q2', 'names' => ['Aland islands football team', 'Aland']],
    ];

    $neither = IdentityResolver::fromRows($names)->withNationalTeams($teams, ['Q10' => 'Aland Region', 'Q11' => 'Aland Isles'], [])
        ->resolveNationalTeam('openfootball', 'r', 'Aland', '2000-01-01');
    $both = IdentityResolver::fromRows($names)->withNationalTeams($teams, ['Q10' => 'Aland', 'Q11' => 'Aland'], [])
        ->resolveNationalTeam('openfootball', 'r', 'Aland', '2000-01-01');

    expect($neither->status)->toBe(Resolution::AMBIGUOUS)
        ->and($neither->candidates)->toBe(['Q1', 'Q2'])
        ->and($both->status)->toBe(Resolution::AMBIGUOUS);
});

it('does not read a club by a one word name that many other names share: Maccabi Haifa is not Maccabi Tel Aviv', function () {
    $resolver = IdentityResolver::fromRows([
        ['qid' => 'Q20', 'names' => ['Maccabi Tel Aviv F.C.', 'Maccabi']],
        ['qid' => 'Q21', 'names' => ['Maccabi Netanya']],
        ['qid' => 'Q22', 'names' => ['Maccabi Petah Tikva']],
        ['qid' => 'Q23', 'names' => ['Maccabi Jaffa']],
        ['qid' => 'Q30', 'names' => ['APOEL F.C.', 'APOEL']],
        ['qid' => 'Q31', 'names' => ['APOEL Nicosia Women']],
    ]);

    $haifa = $resolver->resolveClub('openfootball', 'r', 'Maccabi Haifa', ['Q20'], '2016-01-02', true);
    $apoel = $resolver->resolveClub('openfootball', 'r', 'APOEL Nikosia', ['Q30'], '2016-01-02', true);

    expect($haifa->status)->toBe(Resolution::UNRESOLVED)
        ->and($apoel->qid)->toBe('Q30')
        ->and($apoel->tier)->toBe(5);
});
