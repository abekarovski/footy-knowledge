<?php

use App\Support\TextNormalizer;

it('normalises like the prototype', function (string $input, string $expected) {
    expect(TextNormalizer::norm($input))->toBe($expected);
})->with([
    ['Kylian Mbappé', 'kylian mbappe'],
    ['Zlatan Ibrahimović', 'zlatan ibrahimovic'],
    ['Cesc Fàbregas', 'cesc fabregas'],
    ['Luka Modrić', 'luka modric'],
    ['Son Heung-min', 'son heung min'],
    ['Ballon d’Or', 'ballon dor'],
    ['Đorđević', 'djordjevic'],
    ['Модриќ', 'modric'],
]);

it('turns text into a Longest Word word', function (string $input, ?string $expected) {
    expect(TextNormalizer::lexiconWord($input))->toBe($expected);
})->with([
    ['Hat-trick', 'HATTRICK'],
    ['Substitutions!!', null],
    ['Goalkeepers', 'GOALKEEPERS'],
    ['Ćorluka', 'CORLUKA'],
    ['A', null],
    ['4-4-2', null],
]);
