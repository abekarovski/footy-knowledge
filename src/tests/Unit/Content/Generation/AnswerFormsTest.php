<?php

use App\Content\Generation\Associations\AnswerForms;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

it('lists the generic words, the particles and the suffixes', function () {
    expect(AnswerForms::GENERIC)->toBe([
        'ac', 'acf', 'afc', 'arena', 'as', 'calcio', 'cd', 'cf', 'cfc', 'club', 'ec', 'estadio', 'fc', 'fk', 'football', 'futbol', 'futebol',
        'fussball', 'jk', 'park', 'rc', 'rcd', 'rsc', 'sc', 'sk', 'sl', 'ss', 'ssc', 'stade', 'stadio', 'stadion', 'stadium', 'sv', 'tsg', 'uc',
        'us', 'vfb', 'vfl',
    ])
        ->and(AnswerForms::PARTICLES)->toBe(['da', 'das', 'de', 'del', 'della', 'den', 'der', 'di', 'do', 'dos', 'du', 'la', 'le', 'ten', 'ter', 'van', 'von'])
        ->and(AnswerForms::SUFFIXES)->toBe(['jr', 'junior', 'sr', 'filho', 'neto', 'ii', 'iii']);
});

it('takes the family name with the particles before it', function (string $name, ?string $family) {
    expect(AnswerForms::familyName($name))->toBe($family);
})->with([
    ['Lionel Messi', 'Messi'],
    ['Robin van Persie', 'van Persie'],
    ['Edwin van der Sar', 'van der Sar'],
    ['Kevin De Bruyne', 'De Bruyne'],
    ['Alessandro Del Piero', 'Del Piero'],
    ['Marc-André ter Stegen', 'ter Stegen'],
    ['  Zinedine   Zidane  ', 'Zidane'],
    ['Cristiano Ronaldo dos Santos Aveiro', 'Aveiro'],
    ['Pelé', null],
    ['', null],
    // A suffix is no family name, and the word before it is not taken instead.
    ['Neymar Jr', null],
    ['Neymar Jr.', null],
    ['Vinícius Júnior', null],
    ['José Silva Sr.', null],
    ['João Alves Filho', null],
    ['Carlos Souza Neto', null],
    ['John Smith II', null],
    ['John Smith III', null],
    // Only as the last word.
    ['Júnior Messias', 'Messias'],
    ['Neto Borges', 'Borges'],
]);

it('drops the generic words of a club or stadium name', function (string $name, ?string $short) {
    expect(AnswerForms::withoutGeneric($name))->toBe($short);
})->with([
    ['Arsenal F.C.', 'Arsenal'],
    ['FC Barcelona', 'Barcelona'],
    ['A.C. Milan', 'Milan'],
    ['Real Madrid Club de Fútbol', 'Real Madrid'],
    ['Estadio da Luz', 'Luz'],
    ['Stade de France', 'France'],
    ['Allianz Arena', 'Allianz'],
    ['Paris Saint-Germain F.C.', 'Paris Saint-Germain'],
    ['Stadium', null],
    ['FC', null],
    ['Football Club', null],
    ['Club de Fútbol', null],
    ['Juventus', null],
    ['Old Trafford', null],
    // Without a generic word nothing is dropped, a leading particle included.
    ['Van der Valk', null],
    // A particle that is not next to a dropped generic word belongs to the name.
    ['Le Mans F.C.', 'Le Mans'],
    ['Le Havre AC', 'Le Havre'],
    ['La Paz F.C.', 'La Paz'],
    ['De Meer Stadion', 'De Meer'],
    ['La Rosaleda Stadium', 'La Rosaleda'],
    // A run of particles that starts next to one goes as a whole.
    ['Club de la Unión', 'Unión'],
    ['Unión de la Club', 'Unión'],
    ['Le Club', null],
    // The letters that say what kind of club it is.
    ['AS Roma', 'Roma'],
    ['A.S. Roma', 'Roma'],
    ['SS Lazio', 'Lazio'],
    ['ACF Fiorentina', 'Fiorentina'],
    ['S.L. Benfica', 'Benfica'],
    ['Beşiktaş J.K.', 'Beşiktaş'],
    ['VfB Stuttgart', 'Stuttgart'],
    ['BC Place', null],
    // A founding year at the end goes too; one inside the name does not.
    ['Bologna F.C. 1909', 'Bologna'],
    ['Parma Calcio 1913', 'Parma'],
    ['Como 1907', 'Como'],
    ['TSV 1860 München', null],
    ['Schalke 04', null],
    ['1909', null],
]);

it('knows the short names that no rule gives', function () {
    expect(AnswerForms::shortNames('Q631'))->toBe(['Inter'])
        ->and(AnswerForms::shortNames('Q15789'))->toBe(['Bayern'])
        ->and(AnswerForms::shortNames('Q18741'))->toBe(['Tottenham', 'Spurs'])
        ->and(AnswerForms::shortNames('Q19473'))->toBe(['Huddersfield'])
        ->and(AnswerForms::shortNames('Q19477'))->toBe(['Hull'])
        ->and(AnswerForms::shortNames('Q207373'))->toBe(['Colo-Colo'])
        ->and(AnswerForms::shortNames('Q364698'))->toBe(['Cercle Brugge'])
        // A stadium's too.
        ->and(AnswerForms::shortNames('Q22130'))->toBe(['Riazor'])
        ->and(AnswerForms::shortNames('Q1'))->toBe([]);

    $norms = array_map(TextNormalizer::norm(...), array_merge(...array_values(AnswerForms::SHORT_NAMES)));
    expect($norms)->toBe(array_values(array_unique($norms)));
});

it('displays the short form only when the entity has it as an alias', function () {
    expect(AnswerForms::display('Arsenal F.C.', ['Arsenal', 'The Gunners']))->toBe('Arsenal')
        ->and(AnswerForms::display('Arsenal F.C.', ['arsenal']))->toBe('Arsenal')
        ->and(AnswerForms::display('Arsenal F.C.', ['The Gunners']))->toBe('Arsenal F.C.')
        ->and(AnswerForms::display('Arsenal F.C.', []))->toBe('Arsenal F.C.')
        ->and(AnswerForms::display('Juventus', ['Juve']))->toBe('Juventus')
        ->and(AnswerForms::display('Real Madrid Club de Fútbol', ['Real Madrid']))->toBe('Real Madrid');
});

it('gives a family name the matcher accepts while the first name alone is refused', function () {
    $family = AnswerForms::familyName('Alessandro Del Piero');
    $accepted = [TextNormalizer::norm('Alessandro Del Piero'), TextNormalizer::norm((string) $family)];
    $matcher = new AnswerMatcher;

    expect($matcher->isName(TextNormalizer::norm('Del Piero'), $accepted))->toBeTrue()
        ->and($matcher->isName(TextNormalizer::norm('Alessandro'), $accepted))->toBeFalse();
});
