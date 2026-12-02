<?php

namespace App\Catalogue\Fetch;

use App\Content\Wikidata\RawAnswers;
use Closure;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * One run of `catalogue:fetch --source=wikidata`: its directory (config('catalogue.runs_path')/<Ymd-His>/wikidata),
 * the answers saved there as they arrive (RawAnswers), the day its facts are `retrieved` and a progress line sink.
 *
 * A resumed run (--resume=<directory>) is the same run: it reads the answers saved there, writes new ones next to
 * them and keeps the `retrieved` day of the run that began it (run.json), so the snapshot of a resumed run is the
 * snapshot a run without a failure would have written from the same answers.
 */
final class FetchRun
{
    public const string STATE_FILE = 'run.json';

    public readonly RawAnswers $answers;

    private readonly string $retrieved;

    private readonly int $startedAt;

    /**
     * @param  Closure(string): void|null  $progress  receives one line per phase and batch
     *
     * @throws RuntimeException when $resume is set and $dir holds no saved answers, or the run's state is unreadable
     */
    public function __construct(public readonly string $dir, public readonly bool $resume = false, private readonly ?Closure $progress = null)
    {
        $this->answers = new RawAnswers($dir);
        $this->startedAt = hrtime(true);
        $file = "{$dir}/".self::STATE_FILE;
        if ($resume) {
            if ($this->answers->count() === 0) {
                throw new RuntimeException("--resume: {$dir} holds no saved answers ({$dir}/".RawAnswers::FOLDER.'/*.json.gz).');
            }
            $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $this->retrieved = is_array($state) && is_string($state['retrieved'] ?? null) ? $state['retrieved'] : Carbon::now()->toDateString();
        } else {
            $this->retrieved = Carbon::now()->toDateString();
        }
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Could not create {$dir}");
        }
        if (! $resume || ! is_file($file)) {
            file_put_contents($file, json_encode(['retrieved' => $this->retrieved], JSON_PRETTY_PRINT)."\n");
        }
    }

    /** The `retrieved` day of the facts of this run (Y-m-d). */
    public function retrieved(): string
    {
        return $this->retrieved;
    }

    /** Seconds since this run object was made (this process; a resumed run counts from its own start). */
    public function elapsed(): int
    {
        return intdiv((int) (hrtime(true) - $this->startedAt), 1_000_000_000);
    }

    /** One progress line: "[hh:mm:ss] <text> | memory <MB> MB (peak <MB> MB)". */
    public function say(string $text): void
    {
        if ($this->progress === null) {
            return;
        }
        $elapsed = $this->elapsed();
        ($this->progress)(sprintf(
            '[%02d:%02d:%02d] %s | memory %d MB (peak %d MB)',
            intdiv($elapsed, 3600),
            intdiv($elapsed % 3600, 60),
            $elapsed % 60,
            $text,
            intdiv(memory_get_usage(true), 1048576),
            intdiv(memory_get_peak_usage(true), 1048576),
        ));
    }
}
