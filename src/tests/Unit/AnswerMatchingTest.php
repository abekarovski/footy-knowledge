<?php

use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

// Expected values were produced by running the original quiz's JavaScript (norm, lev, near, isName, hasKeys)
// in Node on the same inputs: tests/Fixtures/matching.json.

function matchingFixture(string $key): array
{
    static $fixture = null;
    $fixture ??= json_decode((string) file_get_contents(__DIR__.'/../Fixtures/matching.json'), true, flags: JSON_THROW_ON_ERROR);

    return $fixture[$key];
}

function answerMatcher(): AnswerMatcher
{
    return new AnswerMatcher;
}

it('normalizes like the original', function (string $input, string $expected) {
    expect(TextNormalizer::norm($input))->toBe($expected);
})->with(fn () => matchingFixture('norm'));

it('computes the Levenshtein distance like the original', function (string $a, string $b, int $expected) {
    expect(answerMatcher()->lev($a, $b))->toBe($expected);
})->with(fn () => matchingFixture('lev'));

it('allows typos by length like the original', function (string $guess, string $target, bool $expected) {
    expect(answerMatcher()->near($guess, $target))->toBe($expected);
})->with(fn () => matchingFixture('near'));

it('matches names like the original', function (string $raw, array $aliases, bool $expected) {
    $guess = TextNormalizer::norm($raw);
    expect(answerMatcher()->isName($guess, $aliases))->toBe($expected);
})->with(fn () => matchingFixture('isName'));

it('matches key groups like the original', function (string $raw, array $keys, bool $expected, string $connection, bool $exact) {
    $guess = TextNormalizer::norm($raw);
    expect(answerMatcher()->hasKeys($guess, $keys))->toBe($expected)
        ->and($guess === TextNormalizer::norm($connection))->toBe($exact);
})->with(fn () => matchingFixture('hasKeys'));
