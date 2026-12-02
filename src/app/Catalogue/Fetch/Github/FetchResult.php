<?php

namespace App\Catalogue\Fetch\Github;

use App\Catalogue\Checks\CheckResult;

/**
 * What a GitHub source fetch produced and nothing written yet: the rows of every file to write, the report lines to
 * print, and the reference checks that ran. The command writes `files` only when every check passed.
 */
final readonly class FetchResult
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $files  rows per snapshot file id (SnapshotWriter::KEYS)
     * @param  list<string>  $lines  the report, in print order
     * @param  list<CheckResult>  $checks
     */
    public function __construct(
        public array $files,
        public array $lines,
        public array $checks,
    ) {}

    public function passed(): bool
    {
        foreach ($this->checks as $check) {
            if (! $check->passed) {
                return false;
            }
        }

        return true;
    }
}
