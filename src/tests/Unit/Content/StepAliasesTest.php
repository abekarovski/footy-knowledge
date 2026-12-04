<?php

use App\Content\Generation\StepAliases;

it('takes the family name of a person', function (string $name, ?string $family) {
    expect(StepAliases::familyName($name, false))->toBe($family);
})->with([
    ['Lionel Messi', 'Messi'],
    ['Virgil van Dijk', 'van Dijk'],
    ['Rafael van der Vaart', 'van der Vaart'],
    ['Virgil Van Dijk', 'Van Dijk'],
    ['Alessandro Del Piero', 'Del Piero'],
    ['Ángel Di María', 'Di María'],
    ['Van Persie', 'Persie'],
    ['Edson Arantes Filho', 'Arantes'],
    ['João Alves Júnior', 'Alves'],
    ['José Silva Jr.', 'Silva'],
    ['Pedro Costa Neto Junior', 'Costa'],
    ['Vinícius Júnior', null],
    ['Pelé', null],
]);

it('takes the first word as the family name where the family name comes first', function () {
    expect(StepAliases::familyName('Son Heung-min', true))->toBe('Son')
        ->and(StepAliases::familyName('Park Ji Sung', true))->toBe('Park')
        ->and(StepAliases::familyName('Son', true))->toBeNull();
});

it('takes the given name of a person', function () {
    expect(StepAliases::givenName('Lionel Messi', false))->toBe('Lionel')
        ->and(StepAliases::givenName('Rafael van der Vaart', false))->toBe('Rafael')
        ->and(StepAliases::givenName('Son Heung-min', true))->toBe('Heung-min')
        ->and(StepAliases::givenName('Park Ji Sung', true))->toBe('Ji Sung')
        ->and(StepAliases::givenName('Pelé', false))->toBeNull()
        ->and(StepAliases::givenName('Pelé', true))->toBeNull();
});

it('lists the nations whose names put the family name first', function () {
    expect(StepAliases::FAMILY_FIRST)->toBe(['Q148', 'Q423', 'Q884', 'Q881', 'Q865', 'Q8646', 'Q14773']);
});

it('shortens a club name to the part without legal forms', function (string $name, array $nations, ?string $short) {
    expect(StepAliases::clubShort($name, $nations))->toBe($short);
})->with([
    ['FC Barcelona', [], 'Barcelona'],
    ['Manchester United F.C.', [], 'Manchester United'],
    ['AFC Ajax', [], 'Ajax'],
    ['1. FC Köln', [], 'Köln'],
    ['TSG 1899 Hoffenheim', [], 'TSG Hoffenheim'],
    ['A.C. Milan', [], 'Milan'],
    ['Club Atlético River Plate', [], 'Atlético River Plate'],
    ['Football Club of Liverpool', [], 'Liverpool'],
    ['Brighton & Hove Albion F.C.', [], 'Brighton & Hove Albion'],
    'a nation name is no short form' => ['FC Andorra', ['Andorra'], null],
    'a nation name in another spelling' => ['CD El Peru', ['el Perú'], null],
    'nothing to drop' => ['Borussia Dortmund', [], null],
    'under four letters' => ['FC Ulm', [], null],
    'nothing left' => ['Football Club', [], null],
]);

it('shortens a stadium name to the part without stadium words', function (string $name, array $nations, ?string $short) {
    expect(StepAliases::stadiumShort($name, $nations))->toBe($short);
})->with([
    ['Wembley Stadium', [], 'Wembley'],
    ['Estadio Santiago Bernabéu', [], 'Santiago Bernabéu'],
    ['Estadio de Mestalla', [], 'Mestalla'],
    ['Stadium of Light', [], 'Light'],
    ['The Hawthorns', [], 'Hawthorns'],
    ['Elland Road', [], 'Elland Road'],
    'a nation name is no short form' => ['Stade de France', ['France'], null],
    'one short word' => ['Estádio da Luz', [], null],
    'only stadium words' => ['Olympic Stadium', [], null],
    'only a short word' => ['Ewood Park', ['Ewood'], null],
]);

it('gives the short names of the competitions that have one', function (string $qid, array $names) {
    expect(StepAliases::competition($qid))->toBe($names);
})->with([
    ['Q19317', ['World Cup']],
    ['Q260858', ['Euro', 'Euros', 'European Championship']],
    ['Q18756', ['Champions League', 'European Cup']],
    ['Q9448', ['English Premier League']],
    ['Q324867', ['LaLiga']],
    ['Q15804', []],
]);

it('gives the words of an answer that a clue may not contain', function () {
    expect(StepAliases::answerWords(['Real Madrid CF']))->toBe(['real', 'madrid'])
        ->and(StepAliases::answerWords(['Estadio de la Cerámica', 'La Cerámica']))->toBe(['ceramica'])
        ->and(StepAliases::answerWords(['The Football Club of Saint-Étienne', 'AS Saint-Étienne']))->toBe(['saint', 'etienne'])
        ->and(StepAliases::answerWords(['Olympique Lyonnais']))->toBe(['lyonnais'])
        ->and(StepAliases::answerWords([]))->toBe([]);
});
