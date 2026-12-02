<?php

namespace App\Catalogue\Checks;

/**
 * The outcome of one reference check: whether it passed, the lines to print (the first says ok or FAILED) and the
 * measured values by name.
 */
final readonly class CheckResult
{
    /**
     * @param  list<string>  $lines
     * @param  array<string, int|null>  $values
     */
    public function __construct(
        public bool $passed,
        public array $lines,
        public array $values,
    ) {}
}
