<?php

use App\Lexicon\NameWords;

// The Longest Word forms of a catalogue name (issue #85). The expected values are what the planning's python reference
// of the same rules gives.

it('writes the family name as one word without spaces, hyphens, apostrophes and accents', function (string $name, ?string $word) {
    expect(NameWords::family($name, null))->toBe($word);
})->with([
    'accents' => ['František Plánička', 'PLANICKA'],
    'apostrophe' => ["Samuel Eto'o", 'ETOO'],
    'hyphen' => ['Pierre-Emile Højbjerg Saint-Maximin', 'SAINTMAXIMIN'],
    'one word' => ['Neymar', 'NEYMAR'],
    'ligature' => ['Luka Đorđević', 'DJORDJEVIC'],
    'nothing left' => ['"Fixture"', null],
    'empty' => ['', null],
    'under 2 letters' => ['Fixture O', null],
    'over 12 letters' => ['Alex Oxlade-Chamberlain', null],
    '12 letters' => ['Fixture Abcdefghijkl', 'ABCDEFGHIJKL'],
    'a digit' => ['Fixture Player2', null],
]);

it('joins a surname particle (del, van, de, di, ...) to the family name: DELPIERO, VANDIJK, DEBRUYNE', function (string $name, string $word) {
    expect(NameWords::family($name, null))->toBe($word);
})->with([
    ['Alessandro Del Piero', 'DELPIERO'],
    ['Virgil van Dijk', 'VANDIJK'],
    ['Kevin De Bruyne', 'DEBRUYNE'],
    ['Ángel Di María', 'DIMARIA'],
    'two particles' => ['Edwin van der Sar', 'VANDERSAR'],
    'the first token is never a particle' => ['Van Persie', 'PERSIE'],
    'the first token stays out of the joined word' => ['Di van Basten', 'VANBASTEN'],
]);

it('takes the last token alone when the word with its particles is over 12 letters: NISTELROOY', function (string $name, ?string $word) {
    expect(NameWords::family($name, null))->toBe($word);
})->with([
    ['Ruud van Nistelrooy', 'NISTELROOY'],
    'two particles over 12' => ['Fixture van der Abcdefghij', 'ABCDEFGHIJ'],
    'the last token is too long too' => ['Fixture van Abcdefghijklm', null],
]);

it('cuts a name at a quoted nickname, a parenthesis, a comma, a conjunction and a suffix', function (string $name, string $word) {
    expect(NameWords::family($name, null))->toBe($word);
})->with([
    'straight quotes' => ['Manuel Francisco "Garrincha" dos Santos', 'DOSSANTOS'],
    'curly quotes' => ['Fixture Player “The Cat”', 'PLAYER'],
    'parenthesis' => ['Ronaldo (born 1976)', 'RONALDO'],
    'comma' => ['Fixture Keeper, the second', 'KEEPER'],
    'conjunction y' => ['José Ortega y Gasset', 'ORTEGA'],
    'conjunction i' => ['Josep Guardiola i Sala', 'GUARDIOLA'],
    'conjunction e' => ['Fixture Silva e Souza', 'SILVA'],
    'suffix' => ['Neymar Junior', 'NEYMAR'],
    'suffixes' => ['Fixture Senior Jr. III', 'SENIOR'],
    'a suffix alone stays' => ['Junior', 'JUNIOR'],
]);

it('takes the first of two tokens as the family name for China, and for Korea when the second has a hyphen', function (string $name, ?string $nation, ?string $word) {
    expect(NameWords::family($name, $nation))->toBe($word);
})->with([
    'South Korea, hyphen' => ['Son Heung-min', 'Q884', 'SON'],
    'North Korea, hyphen' => ['Jong Tae-se', 'Q423', 'JONG'],
    'South Korea, no hyphen' => ['Heungmin Son', 'Q884', 'SON'],
    'South Korea, three tokens' => ['Fixture Son Heung-min', 'Q884', 'HEUNGMIN'],
    'China' => ['Wu Lei', 'Q148', 'WU'],
    'another nation' => ['Son Heung-min', 'Q414', 'HEUNGMIN'],
    'no nation' => ['Son Heung-min', null, 'HEUNGMIN'],
]);

it('gives the names of one word as lexicon words and no name of several words', function () {
    expect(NameWords::oneWords(['Pelé', 'Edson Arantes', 'Inter', 'Saint-Étienne', "N'Golo", 'X', 'Pinturicchio', 'Abcdefghijklm', 'Pele', 'Inter 1908', '']))
        ->toBe(['PELE', 'INTER', 'NGOLO', 'PINTURICCHIO']);
});
