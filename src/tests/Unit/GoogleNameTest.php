<?php

use App\Accounts\GoogleName;
use App\Http\Requests\Account\AccountRules;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Validator;

/** Whether the name passes AccountRules::name() as Laravel validates it (max counts code points). */
function googleNamePassesRule(string $name): bool
{
    return (new Validator(new Translator(new ArrayLoader, 'en'), ['name' => $name], ['name' => AccountRules::name()]))->passes();
}

/** The name's grapheme clusters (what a reader sees as one character each). */
function googleNameGraphemes(string $name): array
{
    preg_match_all('/\X/u', $name, $matches);

    return $matches[0];
}

it('keeps a short Google name, trimmed', function (string $name, string $expected) {
    expect(GoogleName::from($name, 'someone@example.com'))->toBe($expected);
})->with([
    'plain' => ['Gary Lineker', 'Gary Lineker'],
    'padded' => ['  Gary Lineker  ', 'Gary Lineker'],
    'exactly 30' => ['123456789012345678901234567890', '123456789012345678901234567890'],
]);

it('cuts at the account name limit of 30 characters', function () {
    expect(GoogleName::MAX)->toBe(AccountRules::NAME_MAX)
        ->and(AccountRules::NAME_MAX)->toBe(30);
});

it('cuts a long Google name to 30 characters, then trims the end', function () {
    // The 30th character is a space.
    expect(GoogleName::from('Abcdefghijklmnopqrstuvwxyzabc Defgh', 'someone@example.com'))->toBe('Abcdefghijklmnopqrstuvwxyzabc');
});

it('cuts by characters, not bytes', function () {
    $name = GoogleName::from('Óscar Ñúñez Pérez-García Lópezón', 'someone@example.com');

    expect($name)->toBe('Óscar Ñúñez Pérez-García López')
        ->and(mb_strlen($name))->toBe(30)
        ->and(mb_strlen($name, '8bit'))->toBeGreaterThan(30);
});

it('falls back to the email local part for an empty Google name', function (?string $name) {
    expect(GoogleName::from($name, 'gary.lineker@example.com'))->toBe('gary.lineker');
})->with(['null' => null, 'empty' => '', 'blank' => "  \t "]);

it('cuts a long email local part to 30 characters', function () {
    expect(GoogleName::from(null, 'averyveryverylonglocalpartindeed@example.com'))->toBe('averyveryverylonglocalpartinde');
});

it('always gives 1 to 30 characters', function (?string $name, string $email) {
    $length = mb_strlen(GoogleName::from($name, $email));

    expect($length)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(30);
})->with([
    ['G', 'g@example.com'],
    [str_repeat('x', 300), 'g@example.com'],
    [null, 'g@example.com'],
    ['   ', str_repeat('a', 64).'@example.com'],
    [str_repeat('ü', 35), 'g@example.com'],
]);

it('never splits an emoji sequence at the cut', function () {
    $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
    $letters = str_repeat('a', 29);

    $name = GoogleName::from($letters.$family, 'someone@example.com');

    // The family is one grapheme but five code points: 34 in all, over the rule's 30, so it goes as a whole.
    expect($name)->toBe($letters)
        ->and(googleNamePassesRule($name))->toBeTrue();
});

it('keeps an emoji sequence whole when it fits', function () {
    $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

    $name = GoogleName::from('Gary '.$family.' Lineker of Leicester City', 'someone@example.com');

    // 'Gary ' 5 + the family 5 + ' Lineker of Leiceste' 20 = 30 code points in 26 graphemes.
    expect($name)->toBe('Gary '.$family.' Lineker of Leiceste')
        ->and(googleNameGraphemes($name))->toContain($family)
        ->and(googleNamePassesRule($name))->toBeTrue();
});

it('keeps or drops a letter with a combining mark as a whole', function (int $letters, string $expected) {
    $accented = "e\u{0301}";

    $name = GoogleName::from(str_repeat('a', $letters).$accented.'xyz', 'someone@example.com');

    expect($name)->toBe(str_repeat('a', $letters).$expected)
        ->and(googleNamePassesRule($name))->toBeTrue();
})->with([
    // 29 letters + e + combining acute is 31 code points: the cluster goes, never the mark alone.
    'at the cut' => [29, ''],
    // 28 letters + e + combining acute is 30 code points: the cluster stays.
    'just within' => [28, "e\u{0301}"],
]);

it('always passes the account name rule', function (?string $name, string $email) {
    $cut = GoogleName::from($name, $email);

    expect(googleNamePassesRule($cut))->toBeTrue()
        ->and(count(googleNameGraphemes($cut)))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(30);
})->with([
    ['G', 'g@example.com'],
    [str_repeat('x', 300), 'g@example.com'],
    [str_repeat("\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", 10), 'g@example.com'],
    [str_repeat("e\u{0301}", 20), 'g@example.com'],
    // One grapheme longer than 30 code points: nothing of the name fits, so the email local part is used.
    ['a'.str_repeat("\u{0301}", 35), 'gary@example.com'],
    [null, 'g@example.com'],
]);

it('falls back to the email local part when the first grapheme alone is over 30 code points', function () {
    expect(GoogleName::from('a'.str_repeat("\u{0301}", 35).'bc', 'gary@example.com'))->toBe('gary');
});
