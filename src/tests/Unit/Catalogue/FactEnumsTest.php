<?php

use App\Enums\Confirmation;
use App\Enums\DatePrecision;
use App\Enums\FactSource;

// The values are stored in varchar columns of 5 (precision), 12 (source) and 11 (confirmation) characters.

it('names the precisions, sources and confirmations the columns store', function () {
    expect(array_column(DatePrecision::cases(), 'value'))->toBe(['day', 'month', 'year'])
        ->and(array_column(FactSource::cases(), 'value'))->toBe(['wikidata', 'openfootball', 'martj42'])
        ->and(array_column(Confirmation::cases(), 'value'))->toBe(['confirmed', 'single', 'conflicting']);
});

it('fits every value into its column', function () {
    expect(max(array_map('strlen', array_column(DatePrecision::cases(), 'value'))))->toBeLessThanOrEqual(5)
        ->and(max(array_map('strlen', array_column(FactSource::cases(), 'value'))))->toBeLessThanOrEqual(12)
        ->and(max(array_map('strlen', array_column(Confirmation::cases(), 'value'))))->toBeLessThanOrEqual(11);
});
