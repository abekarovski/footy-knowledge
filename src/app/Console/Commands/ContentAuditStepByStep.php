<?php

namespace App\Console\Commands;

use App\Content\Generation\FirstClueCounter;
use App\Content\Generation\StepAudit;
use App\Content\Generation\StepByStepFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Audits the generated Step by Step file (#135): per answer kind the puzzles, the first clues that name nobody, the
 * clue pairs that restate a fact, the clue types and the difficulty counts, as markdown tables (App\Content\Generation\
 * StepAudit). Reads the file, never writes it; with --before the tables carry a Before and an After column. A file in
 * the new format (items with a `first`) is also checked against the synced catalogue, and the command exits 1 on any
 * violation: a first clue true of more entities than first_clue_max_candidates or than the item says, a source
 * reference whose catalogue row is `conflicting`, and every rule of the audit. A file in the old format only prints.
 */
#[Signature('content:audit-step-by-step {--path= : Directory of the file to audit instead of config content.generated_path} {--before= : Directory of a second file, the Before column} {--out= : Write the tables to this file instead of printing them}')]
#[Description('Audit the generated Step by Step file: first clues and repeated facts, before and after')]
class ContentAuditStepByStep extends Command
{
    public function handle(FirstClueCounter $counter): int
    {
        $path = $this->option('path');
        $items = $this->read(is_string($path) && $path !== '' ? $path : (string) config('content.generated_path'));
        $before = $this->option('before');
        $max = (int) config('content.step_by_step.max_per_type');

        if ($items === null) {
            return self::FAILURE;
        }

        $report = StepAudit::report($items, $max);
        $markdown = StepAudit::markdown($report, null);

        if (is_string($before) && $before !== '') {
            $old = $this->read($before);

            if ($old === null) {
                return self::FAILURE;
            }

            $markdown = StepAudit::markdown(StepAudit::report($old, $max), $report);
        }

        $out = $this->option('out');

        if (is_string($out) && $out !== '') {
            File::ensureDirectoryExists(dirname($out));
            File::put($out, $markdown."\n");
            $this->info("Wrote the audit to $out.");
        } else {
            array_map($this->line(...), explode("\n", $markdown));
        }

        if (! array_any($items, fn (array $item): bool => array_key_exists('first', $item))) {
            $this->line('Old format (no first clue): '.count($report['violations']).' rule violations, not listed.');

            return self::SUCCESS;
        }

        $violations = [
            ...$report['violations'],
            ...StepAudit::firstClues($items, $counter, (int) config('content.step_by_step.first_clue_max_candidates')),
            ...StepAudit::conflicting($items),
        ];

        foreach ($violations as $violation) {
            $this->error($violation);
        }

        $this->line(count($violations).' violations.');

        return $violations === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<array<string, mixed>>|null the decoded items, null (and an error printed) without a readable file
     */
    private function read(string $dir): ?array
    {
        $file = mb_rtrim($dir, '/').'/'.StepByStepFile::FILE;
        $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            $this->error("$file is missing or is not a JSON list.");

            return null;
        }

        /** @var list<array<string, mixed>> $decoded */
        return $decoded;
    }
}
