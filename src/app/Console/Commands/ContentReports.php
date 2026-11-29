<?php

namespace App\Console\Commands;

use App\Enums\ReportStatus;
use App\Models\ContentReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Lists the players' "Report a problem" reports of one status, oldest first, with the puzzle key (puzzles.label)
 * they point at ("-" for Longest Word, whose word is at the start of the note).
 */
#[Signature('content:reports {--status=pending : pending, fixed or rejected}')]
#[Description('List the players\' content reports of a status')]
class ContentReports extends Command
{
    public function handle(): int
    {
        $value = (string) $this->option('status');
        $status = ReportStatus::tryFrom($value);
        if ($status === null) {
            $valid = implode(', ', array_map(fn (ReportStatus $s) => $s->value, ReportStatus::cases()));
            $this->error("Unknown status \"{$value}\". Use one of: {$valid}.");

            return self::FAILURE;
        }

        $reports = ContentReport::query()->with('puzzle')->where('status', $status)->orderBy('id')->get();
        if ($reports->isEmpty()) {
            $this->info("No {$status->value} reports.");

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Created', 'Game', 'Puzzle', 'Target', 'Note'],
            $reports->map(fn (ContentReport $r) => [
                $r->id,
                $r->created_at->toDateTimeString(),
                $r->game->value,
                $r->puzzle->label ?? '-',
                $r->target,
                $r->note,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
