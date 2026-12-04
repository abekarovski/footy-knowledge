<?php

use App\Content\Generation\Associations\WordFilter;

it('lists the exempt words', function () {
    expect(WordFilter::EXEMPT)->toBe(['ac', 'afc', 'and', 'at', 'born', 'cf', 'club', 'de', 'del', 'fc', 'football', 'for', 'in', 'la', 'le', 'national', 'of', 'players', 'sc', 'team', 'the', 'who']);
});

it('collects the normalised words of every text without the exempt ones', function () {
    expect(WordFilter::words('Real Madrid CF', 'Los Blancos', 'The Club of Madrid'))
        ->toBe(['real' => true, 'madrid' => true, 'los' => true, 'blancos' => true])
        ->and(WordFilter::words('Atlético', ' ucl ', 'Saint-Germain'))
        ->toBe(['atletico' => true, 'ucl' => true, 'saint' => true, 'germain' => true])
        ->and(WordFilter::words('the national football team', ''))->toBe([])
        ->and(WordFilter::words())->toBe([]);
});

it('finds a clue that holds one of the words', function (string $clue, bool $clashes) {
    $words = WordFilter::words('Real Madrid', 'Founded in 1902', 'Atlético');

    expect(WordFilter::clashes($clue, $words))->toBe($clashes);
})->with([
    ['Madrid', true],
    ['Derby of MADRID', true],
    ['Born 1902', true],
    ['Atletico', true],
    ['Real-time', true],
    // A word grown from one of them, or one it grew from, gives it away as well.
    ['Madridista', true],
    ['Founding member', false],
    ['The club', false],
    ['Born in 1903', false],
    ['', false],
]);

it('finds a clue that is the stem of one of the words', function (string $clue, string $answer, bool $clashes) {
    expect(WordFilter::clashes($clue, WordFilter::words($answer)))->toBe($clashes);
})->with([
    ['Ankara', 'Ankaraspor', true],
    ['Hamburg', 'Hamburger SV', true],
    ['Brest', 'Stade Brestois 29', true],
    ['Liepāja', 'FK Liepājas Metalurgs', true],
    // Only from 5 characters on: shorter beginnings are shared by chance.
    ['Real', 'Realm', false],
    ['Born 1990', '19900', false],
    // A shared beginning is not enough: one word has to hold the whole of the other.
    ['Manchester', 'Mancunians', false],
]);

it('clashes with nothing when there are no words', function () {
    expect(WordFilter::clashes('Madrid', []))->toBeFalse();
});
